<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Dto;

/**
 * What the answer that really reached the chat did with the outbound files of one set, as opposed to
 * OutboundFileClassificationDto, which is the split planned before the publication.
 *
 * The tail step reads the report against that classification: every accepted file the report does not
 * name as delivered belongs to the tail, so a set the block refused is still delivered - exactly once.
 * No report at all means no answer showed a block of its own, and the tail owns the whole set.
 */
final class OutboundFileDeliveryReportDto
{
	/**
	 * @param list<int> $deliveredInBlockFileIds files the published payload shows in its file block
	 * @param list<int> $deliveredInGalleryFileIds files the published payload shows in its gallery block
	 * @param array<string, int> $fallbackReasons OutboundFileFallbackReason value => affected file count,
	 *     the reasons of the classification plus the ones the assembly itself added
	 */
	public function __construct(
		public readonly array $deliveredInBlockFileIds = [],
		public readonly array $deliveredInGalleryFileIds = [],
		public readonly array $fallbackReasons = [],
	)
	{
	}
}
