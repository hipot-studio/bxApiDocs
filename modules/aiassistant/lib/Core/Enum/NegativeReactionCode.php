<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Enum;

enum NegativeReactionCode: string
{
	case NEUTRAL_FACE = 'NEUTRAL_FACE';
	case CRY = 'CRY';
	case WONDER = 'WONDER';
	case SLIGHTLY_FROWNING_FACE = 'SLIGHTLY_FROWNING_FACE';
	case LOUDLY_CRYING_FACE = 'LOUDLY_CRYING_FACE';
	case CONFUSED_FACE = 'CONFUSED_FACE';
	case FLUSHED_FACE = 'FLUSHED_FACE';
	case THINKING_FACE = 'THINKING_FACE';
	case ANGRY = 'ANGRY';
	case FACE_WITH_THERMOMETER = 'FACE_WITH_THERMOMETER';
	case FACEPALM = 'FACEPALM';
	case POO = 'POO';
	case DISLIKE = 'DISLIKE';
	case PLEADING_FACE = 'PLEADING_FACE';
	case CLOWN_FACE = 'CLOWN_FACE';
	case BOMB = 'BOMB';
	case QUESTION_MARK = 'QUESTION_MARK';
	case EXCLAMATION_MARK = 'EXCLAMATION_MARK';

	public static function isNegative(string $reactionCode): bool
	{
		return self::tryFrom($reactionCode) !== null;
	}

	public static function getAllValues(): array
	{
		return array_column(self::cases(), 'value');
	}
}

