<?php

declare(strict_types=1);

namespace App\Notification\Handler\Task;

use App\Auth\Contract\UserDirectory;
use App\Notification\Enum\NoEmailReason;
use App\Task\Contract\TaskAssigned;
use App\Task\Contract\TaskDirectory;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Exception\RfcComplianceException;

/**
 * Logs what it decided, sent or not and why, so that "I got no email" can be answered (ADR 0048).
 * Ids only: never the address or the title.
 */
#[AsMessageHandler(bus: 'event.bus')]
#[WithMonologChannel('notification')]
final readonly class SendTaskAssignedEmail
{
    public function __construct(
        private TaskDirectory $tasks,
        private UserDirectory $users,
        private MailerInterface $mailer,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(TaskAssigned $event): void
    {
        if ($event->assigneeId === $event->actorId) {
            $this->logNotSent($event, NoEmailReason::SELF_ASSIGNED);

            return;
        }

        // The worker runs later: the task may be gone or handed on by now. Whoever lost access
        // was taken off their tasks too, so this also keeps the title from them.
        $task = $this->tasks->find($event->taskId);
        if (null === $task) {
            $this->logNotSent($event, NoEmailReason::TASK_GONE);

            return;
        }

        if ($task->assigneeId !== $event->assigneeId) {
            $this->logNotSent($event, NoEmailReason::HANDED_ON);

            return;
        }

        $recipient = $this->users->findEmailById($event->assigneeId);
        if (null === $recipient) {
            $this->logNotSent($event, NoEmailReason::NO_ADDRESS);

            return;
        }

        try {
            $email = $this->email($recipient, $task->title);
        } catch (RfcComplianceException) {
            // Registration accepts a little more than Mime does. A retry would not help, and the error names the address.
            $this->logNotSent($event, NoEmailReason::UNUSABLE_ADDRESS);

            return;
        }

        $this->mailer->send($email);
        $this->logger->info('Assignment email sent', [
            'task_id' => $event->taskId->toRfc4122(),
            'assignee_id' => $event->assigneeId,
        ]);
    }

    private function logNotSent(TaskAssigned $event, NoEmailReason $reason): void
    {
        $this->logger->log($reason->logLevel(), 'Assignment email not sent', [
            'task_id' => $event->taskId->toRfc4122(),
            'assignee_id' => $event->assigneeId,
            'reason' => $reason->value,
        ]);
    }

    // Not who assigned it: the API never shows one user another's email.
    private function email(string $recipient, string $taskTitle): Email
    {
        return (new Email())
            ->to($recipient)
            ->subject(sprintf('You were assigned "%s"', $taskTitle))
            ->text(sprintf("A task was assigned to you:\n\n%s\n", $taskTitle));
    }
}
