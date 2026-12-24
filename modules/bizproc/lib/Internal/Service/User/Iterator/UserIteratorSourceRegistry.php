<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\User\Iterator;

/**
 * The closed list of the sources a chain value may name: the kind is a key of the data, the class behind it
 * is never taken from the data. The sources are injectable for tests only, the kinds are not.
 */
final class UserIteratorSourceRegistry
{
	public const KIND_STATIC = 'static';
	public const KIND_STRUCTURE = 'structure';

	public function __construct(
		private readonly ?UserIteratorStepSource $staticSource = null,
		private readonly ?UserIteratorStepSource $structureSource = null,
	)
	{
	}

	public function get(string $kind): ?UserIteratorStepSource
	{
		return match ($kind)
		{
			self::KIND_STATIC => $this->staticSource ?? new StaticUserIteratorStepSource(),
			self::KIND_STRUCTURE => $this->structureSource ?? StructureUserIteratorStepSource::createDefault(),
			default => null,
		};
	}
}
