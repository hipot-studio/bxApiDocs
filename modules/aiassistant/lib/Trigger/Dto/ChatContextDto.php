<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Dto;

final class ChatContextDto
{
    public function __construct(
        public readonly ?string $entityId = null,
        public readonly array $contextData = [],
        public readonly ?string $suggestedTitle = null,
        public readonly ?string $initialMessage = null,
        public readonly ?string $existingMessage = null,
    ) {}

    public static function fromArray(array $data): self
    {
        return new self(
            entityId: isset($data['entityId']) ? (string)$data['entityId'] : null,
            contextData: is_array($data['contextData'] ?? null) ? $data['contextData'] : [],
            suggestedTitle: isset($data['suggestedTitle']) ? (string)$data['suggestedTitle'] : null,
            initialMessage: isset($data['initialMessage']) ? (string)$data['initialMessage'] : null,
            existingMessage: isset($data['existingMessage']) ? (string)$data['existingMessage'] : null,
        );
    }
}
