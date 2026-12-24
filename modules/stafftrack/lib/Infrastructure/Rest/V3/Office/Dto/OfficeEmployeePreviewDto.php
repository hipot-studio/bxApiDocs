<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3\Office\Dto;

use Bitrix\Rest\V3\Dto\Dto;

final class OfficeEmployeePreviewDto extends Dto
{
	public const NO_MOVES_FINGERPRINT = 'da39a3ee5e6b4b0d3255bfef95601890afd80709';

	public int $total;
	public int $limit;
	public int $addedCount;
	public int $moversCount;
	public string $movesFingerprint;
	public array $movers;
	public bool $hasMore;

	public static function fromPage(array $page): self
	{
		$fingerprint = (string)$page['movesFingerprint'];

		$dto = new self();
		$dto->total = (int)$page['total'];
		$dto->limit = (int)$page['limit'];
		$dto->addedCount = (int)$page['addedCount'];
		$dto->moversCount = (int)$page['moversCount'];
		$dto->movesFingerprint = $fingerprint === '' ? self::NO_MOVES_FINGERPRINT : $fingerprint;
		$dto->movers = array_map(
			static fn (array $mover): array => [
				'userId' => (int)$mover['userId'],
				'name' => (string)$mover['name'],
				'fromOfficeId' => (int)$mover['fromOfficeId'],
				'fromOfficeTitle' => (string)$mover['fromOfficeTitle'],
			],
			array_values($page['items']),
		);
		$dto->hasMore = (bool)$page['hasMore'];

		return $dto;
	}
}
