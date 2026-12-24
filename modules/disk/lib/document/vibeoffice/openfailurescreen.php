<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice;

use Bitrix\Disk\Document\Vibeoffice\Open\StubKind;

final class OpenFailureScreen
{
	public static function forKind(StubKind $kind): array
	{
		[$title, $description] = match ($kind)
		{
			StubKind::NoAccess => [
				'DISK_FILE_EDITOR_VIBEOFFICE_STUB_NO_ACCESS_TITLE',
				'DISK_FILE_EDITOR_VIBEOFFICE_STUB_NO_ACCESS_DESCR',
			],
			StubKind::CannotOpen => [
				'DISK_FILE_EDITOR_VIBEOFFICE_STUB_CANNOT_OPEN_TITLE',
				'DISK_FILE_EDITOR_VIBEOFFICE_OPEN_413_OTHER_DESCR',
			],
			StubKind::EditorUnavailable => [
				'DISK_FILE_EDITOR_VIBEOFFICE_STUB_EDITOR_UNAVAILABLE_TITLE',
				'DISK_FILE_EDITOR_VIBEOFFICE_STUB_EDITOR_UNAVAILABLE_DESCR',
			],
			StubKind::Outage => [
				'DISK_FILE_EDITOR_VIBEOFFICE_STUB_OUTAGE_TITLE',
				'DISK_FILE_EDITOR_VIBEOFFICE_STUB_OUTAGE_DESCR',
			],
			StubKind::DocumentFull => [
				'DISK_FILE_EDITOR_VIBEOFFICE_STUB_DOCUMENT_FULL_TITLE',
				'DISK_FILE_EDITOR_VIBEOFFICE_STUB_DOCUMENT_FULL_DESCR',
			],
		};

		$screen = [
			'kind' => $kind->value,
			'title' => $title,
			'description' => $description,
			'fileName' => false,
			'fileSize' => false,
			'actions' => ['return', 'download'],
		];
		if ($kind === StubKind::Outage)
		{
			$screen['diagnostic'] = 'DISK_FILE_EDITOR_VIBEOFFICE_OPEN_DIAGNOSTIC';
		}

		return $screen;
	}
}
