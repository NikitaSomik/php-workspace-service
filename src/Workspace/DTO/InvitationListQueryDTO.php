<?php

declare(strict_types=1);

namespace App\Workspace\DTO;

use App\Shared\Http\PageQueryDTO;
use App\Shared\Http\QueryPayload;
use Symfony\Component\Validator\Constraints as Assert;

readonly class InvitationListQueryDTO implements QueryPayload
{
    public function __construct(
        #[Assert\Valid]
        public PageQueryDTO $page = new PageQueryDTO(),
    ) {
    }
}
