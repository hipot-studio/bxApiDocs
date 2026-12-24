<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Open;

enum OpenCause: string
{
	case Initial = 'initial';
	case SessionEnded = 'session_ended';
	case EditorLoadFailed = 'editor_load_failed';
	case EditorNotice = 'editor_notice';
	case StartEdit = 'start_edit';
	case ReopenLoop = 'reopen_loop';
	case ViewFailed = 'view_failed';

	public function isEditorUnavailable(?string $endedCause): bool
	{
		return $this === self::ViewFailed
			|| ($this === self::EditorLoadFailed && in_array($endedCause, ['api-js-load-failed', 'session-check-refused'], true));
	}
}
