<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\CreatorNotify;

use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

class CreatorNotifyMessages
{
	public function fileChanged(string $name, string $url, bool $actorFemale): array
	{
		return $this->createFields('DISK_CREATOR_NOTIFY_FILE_CHANGED', $name, $url, $actorFemale);
	}

	public function fileDeleted(string $name, string $url, bool $actorFemale): array
	{
		return $this->createFields('DISK_CREATOR_NOTIFY_FILE_DELETED', $name, $url, $actorFemale);
	}

	public function folderDeleted(string $name, string $url, bool $actorFemale): array
	{
		return $this->createFields('DISK_CREATOR_NOTIFY_FOLDER_DELETED', $name, $url, $actorFemale);
	}

	public function filesDeleted(string $name, string $url, int $restCount, bool $actorFemale): array
	{
		return $this->createFields('DISK_CREATOR_NOTIFY_FILES_DELETED', $name, $url, $actorFemale, $restCount);
	}

	public static function escapeName(string $name): string
	{
		return str_replace(['[', ']'], ['(', ')'], htmlspecialcharsbx($name));
	}

	private function createFields(
		string $code,
		string $name,
		string $url,
		bool $actorFemale,
		?int $restCount = null,
	): array
	{
		$code .= $actorFemale ? '_F' : '_M';
		$link = '<a href="' . htmlspecialcharsbx($url) . '">' . self::escapeName($name) . '</a>';

		return [
			'NOTIFY_MESSAGE' => static fn(?string $languageId = null): string => self::render(
				$code,
				$link,
				$restCount,
				$languageId,
			),
			'NOTIFY_MESSAGE_OUT' => static fn(?string $languageId = null): string => self::render(
				$code,
				$name,
				$restCount,
				$languageId,
			) . "\n" . $url,
		];
	}

	private static function render(string $code, string $name, ?int $restCount, ?string $languageId): string
	{
		$replace = ['#NAME#' => $name];
		if ($restCount !== null)
		{
			$replace['#COUNT#'] = $restCount;

			return (string)Loc::getMessagePlural($code, $restCount, $replace, $languageId);
		}

		return (string)Loc::getMessage($code, $replace, $languageId);
	}
}
