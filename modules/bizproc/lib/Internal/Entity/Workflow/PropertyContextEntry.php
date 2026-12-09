<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Workflow;

/**
 * Output snapshot of one activity in the property context. It is an object rather than an array so that
 * the payloads of all later activities share it in the serialized workflow too: serialize() writes a
 * repeated object once and refers to it after, while every copy of an array is written in full.
 *
 * The generation is the number of the pass of the activity that wrote the snapshot. An entry saved before
 * generations were written has none: unserialize() leaves the property uninitialized, so read it with `??`.
 */
final class PropertyContextEntry
{
	public function __construct(
		public readonly array $fields,
		public readonly ?int $generation = null,
	)
	{
	}
}
