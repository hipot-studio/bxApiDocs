<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Repository;

use Bitrix\AiAssistant\Trigger\Model\UserTriggerStateTable;
use Bitrix\Main\Type\DateTime;

class UserTriggerStateRepository
{
    public function isClosedByUser(int $userId, int $triggerId): bool
    {
        $row = UserTriggerStateTable::query()
            ->setSelect(['CLOSED_BY_USER'])
            ->where('USER_ID', $userId)
            ->where('TRIGGER_ID', $triggerId)
            ->fetch();

        return $row !== false && $row['CLOSED_BY_USER'] === 'Y';
    }

    public function markClosedByUser(int $userId, int $triggerId): void
    {
        $now = new DateTime();

        UserTriggerStateTable::merge(
            [
                'USER_ID' => $userId,
                'TRIGGER_ID' => $triggerId,
                'CLOSED_BY_USER' => 'Y',
                'UPDATED_AT' => $now,
            ],
            [
                'CLOSED_BY_USER' => 'Y',
                'UPDATED_AT' => $now,
            ],
            ['USER_ID', 'TRIGGER_ID'],
        );
    }
}
