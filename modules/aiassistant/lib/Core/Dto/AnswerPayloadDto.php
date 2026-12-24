<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Dto;

use Bitrix\AiAssistant\Core\Message\SourceData;
use Bitrix\Im\V2\Public\Message\BlocksBuilder\BlockItem;

/**
 * Everything one assembly of a final answer payload needs.
 *
 * Carries no logic of its own: the text arrives already converted and marked up, the files already
 * classified. The defaults describe an answer with neither pictures nor a thinking fold.
 */
class AnswerPayloadDto
{
	/**
	 * @param string $text final answer text, ready to be shown
	 * @param SourceData[] $sources sources of the answer; ids that are not positive are dropped by the assembler
	 * @param int[] $galleryFileIds disk ids of the pictures of the gallery block, from OutboundFileClassificationDto
	 * @param int $undeliveredImageCount pictures of the turn nobody will see, from OutboundFileClassificationDto
	 * @param string[] $thinkingSteps lines of the folded thinking block
	 * @param string|null $thinkingDuration caption of the fold, required once $thinkingSteps is not empty
	 * @param bool $forceBlock true forbids the assembler to answer with null when there are neither sources
	 *     nor pictures; the merge path passes true, a fresh post passes false
	 * @param int[] $fileBlockFileIds disk ids of the files the one file block of the answer shows, from
	 *     OutboundFileClassificationDto
	 * @param array<string, int> $fallbackReasons OutboundFileFallbackReason value => number of files that
	 *     route took, from OutboundFileClassificationDto; the assembler turns them into the notice
	 * @param BlockItem|null $surveyBlock the form of the feedback survey, already decided on by the
	 *     caller; the assembler only puts it last and never asks whether it belongs here
	 */
	public function __construct(
		public readonly string $text,
		public readonly array $sources = [],
		public readonly array $galleryFileIds = [],
		public readonly int $undeliveredImageCount = 0,
		public readonly array $thinkingSteps = [],
		public readonly ?string $thinkingDuration = null,
		public readonly bool $forceBlock = false,
		public readonly array $fileBlockFileIds = [],
		public readonly array $fallbackReasons = [],
		public readonly ?BlockItem $surveyBlock = null,
	)
	{
	}
}
