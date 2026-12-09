<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan\Contract;

/**
 * How a source reads its queue for a query ({@see RunScanQuery}).
 */
enum RunScanReadMode: string
{
	/** The window of the queue after the cursor: K rows of the index of the queue at most. */
	case Window = 'window';
	/** The runs whose reference moment lies in the band (from, to], in the order of the queue. */
	case Band = 'band';
	/** The runs of one template of a pair, in the order the template keeps them, after a position. */
	case CatchUp = 'catchUp';
}
