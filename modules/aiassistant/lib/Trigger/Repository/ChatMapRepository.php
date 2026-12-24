<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Repository;

use Bitrix\AiAssistant\Trigger\Model\ChatMapTable;
use Bitrix\Main\Type\DateTime;

final class ChatMapRepository
{
    public function findChatId(int $userId, int $triggerId, string $entityId): ?int
    {
        $row = ChatMapTable::query()
            ->setSelect(['CHAT_ID'])
            ->where('USER_ID', $userId)
            ->where('TRIGGER_ID', $triggerId)
            ->where('ENTITY_ID', $entityId)
            ->fetch();

        return $row === false ? null : (int)$row['CHAT_ID'];
    }

    public function upsert(int $userId, int $triggerId, string $entityId, int $chatId): void
    {
        $now = new DateTime();

        ChatMapTable::merge(
            [
                'USER_ID' => $userId,
                'TRIGGER_ID' => $triggerId,
                'ENTITY_ID' => $entityId,
                'CHAT_ID' => $chatId,
                'UPDATED_AT' => $now,
            ],
            [
                'CHAT_ID' => $chatId,
                'UPDATED_AT' => $now,
            ],
            ['USER_ID', 'TRIGGER_ID', 'ENTITY_ID'],
        );
    }

    public function delete(int $userId, int $triggerId, string $entityId): void
    {
        ChatMapTable::deleteByFilter([
            '=USER_ID' => $userId,
            '=TRIGGER_ID' => $triggerId,
            '=ENTITY_ID' => $entityId,
        ]);
    }
}
