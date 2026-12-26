<?php

declare(strict_types=1);

namespace App\Notification\Handler\Task;

use App\Auth\Contract\UserDirectory;
use App\Notification\Enum\NoEmailReason;
use App\Notification\Mailer\OneLine;
use App\Task\Contract\TaskAssigned;
use App\Task\Contract\TaskDirectory;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Exception\RfcComplianceException;

/**
 * Logs what it decided, sent or not and why, so that "I got no email" can be answered (ADR 0048).
 * Ids only: never the address, the title or a name.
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
        #[Autowire(env: 'FRONTEND_URL')]
        private string $frontendUrl,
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
            $email = $this->email($recipient, $task->title, $event);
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

    private function email(string $recipient, string $taskTitle, TaskAssigned $event): Email
    {
        $title = OneLine::of($taskTitle);
        // By name only: a teammate's email is for those who manage the workspace (ADR 0058).
        $assignerName = $this->findNameOfWhoAssigned($event);
        $assigned = null === $assignerName ? 'You were assigned' : sprintf('%s assigned you', OneLine::of($assignerName));

        return (new Email())
            ->to($recipient)
            ->subject(sprintf('%s "%s"', $assigned, $title))
            ->text(<<<TEXT
                {$assigned} a task:

                {$title}

                Open it:
                {$this->frontendUrl}/workspaces/{$event->workspaceId->toRfc4122()}/tasks/{$event->taskId->toRfc4122()}

                TEXT);
    }

    /** Null when the account is gone. */
    private function findNameOfWhoAssigned(TaskAssigned $event): ?string
    {
        $identities = $this->users->findIdentitiesByIds([$event->actorId]);

        return isset($identities[$event->actorId]) ? $identities[$event->actorId]->name : null;
    }
}
