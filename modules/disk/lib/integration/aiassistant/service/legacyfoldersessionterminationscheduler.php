<?php

declare(strict_types=1);

namespace Bitrix\Disk\Integration\AiAssistant\Service;

use Bitrix\Disk\BaseObject;
use Bitrix\Disk\Document\SessionTerminationServiceFactory;
use Bitrix\Disk\Folder;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Disk\Security\SecurityContext;
use Bitrix\Disk\TypeFile;
use Bitrix\Main\Application;

final class LegacyFolderSessionTerminationScheduler implements FolderSessionTerminationScheduler
{
	public function prepare(Folder $folder, SecurityContext $securityContext): FolderSessionTerminationPlan
	{
		$objects = $folder->getDescendants($securityContext, [
			'filter' => [
				'=TYPE' => ObjectTable::TYPE_FILE,
				'@TYPE_FILE' => [TypeFile::FLIPCHART, TypeFile::DOCUMENT, TypeFile::PDF],
			],
		]);
		$boards = [];
		foreach ($objects as $object)
		{
			$boards[] = $object->getRealObject();
		}

		return new FolderSessionTerminationPlan($folder, $boards);
	}

	public function schedule(FolderSessionTerminationPlan $plan): void
	{
		Application::getInstance()->addBackgroundJob(
			static function () use ($plan): void {
				self::terminate($plan->folder);
			},
		);

		if ($plan->boards !== [])
		{
			Application::getInstance()->addBackgroundJob(
				static function () use ($plan): void {
					foreach ($plan->boards as $board)
					{
						self::terminate($board);
					}
				},
			);
		}
	}

	private static function terminate(BaseObject $object): void
	{
		foreach ((new SessionTerminationServiceFactory($object))->createAll() as $service)
		{
			$service->terminateSessionsWithInsufficientRights();
		}
	}
}
