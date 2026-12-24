<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Open;

use Bitrix\Disk\Document\Models\DocumentSession;

final readonly class OpenRequest
{
	/** The channel has checked the entry and any current viewer before constructing this request. */
	public function __construct(
		public OpenOperationToken $token,
		public string $requestedMode,
		public OpenCause $cause,
		public ?string $endedCause = null,
		public ?string $endedEditorKey = null,
		public ?DocumentSession $currentView = null,
		public ?OpenReason $entryRefusal = null,
		public ?OpenReason $readinessRefusal = null,
		public ?OpenReason $viewReason = null,
	)
	{
		if (!in_array($requestedMode, ['edit', 'view'], true) || ($currentView !== null && !$currentView->isView()))
		{
			throw new \InvalidArgumentException('Invalid document opening mode.');
		}
	}

	public function endedKey(string $key): ?string
	{
		return $key === 'edit' && $this->endedEditorKey !== ''
			&& in_array($this->cause, [OpenCause::SessionEnded, OpenCause::ReopenLoop], true)
			? $this->endedEditorKey : null;
	}
}
