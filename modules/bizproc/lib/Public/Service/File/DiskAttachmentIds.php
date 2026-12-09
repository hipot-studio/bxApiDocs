<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\File;

/**
 * Ids of Disk objects of a «Disk» attachment split by who vouches for them. The template vouches for a trusted id:
 * it is chosen by hand, a result of an activity, a constant of the template or a value of the type S:DiskFile.
 * An untrusted id comes from the data of the process: a field of the document, a parameter, a variable.
 */
final readonly class DiskAttachmentIds
{
	/**
	 * @param list<int> $trusted positive ids without repeats, in the order first seen
	 * @param list<int> $untrusted positive ids without repeats, in the order first seen; none of them is trusted
	 */
	public function __construct(
		public array $trusted,
		public array $untrusted,
	)
	{
	}
}
