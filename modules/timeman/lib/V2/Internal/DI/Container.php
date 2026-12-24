<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Internal\DI;

use Bitrix\Main\ObjectNotFoundException;
use Bitrix\Timeman\Repository\Worktime\WorktimeRepository;
use Bitrix\Timeman\V2\Internal\Integration\Forum\CommentReader;
use Bitrix\Timeman\V2\Internal\Integration\Socialnetwork\FullReportLivefeedService;
use Bitrix\Timeman\V2\Internal\Repository\FileRepository;
use Bitrix\Timeman\V2\Internal\Service\UserAutomaticModeConfigurationResolver;
use Bitrix\Timeman\V2\Internal\Repository\FullReportRepository;
use Bitrix\Timeman\V2\Internal\Repository\InMemoryUserRepository;
use Bitrix\Timeman\V2\Internal\Repository\Mapper\FileMapper;
use Bitrix\Timeman\V2\Internal\Repository\Mapper\UserMapper;
use Bitrix\Timeman\V2\Internal\Repository\RecordIntentStateRepository;
use Bitrix\Timeman\V2\Internal\Repository\RecordRepository;
use Bitrix\Timeman\V2\Internal\Repository\ReportRepository;
use Bitrix\Timeman\V2\Internal\Repository\ScheduleRepository;
use Bitrix\Timeman\V2\Internal\Repository\ShiftRepository;
use Bitrix\Timeman\V2\Internal\Repository\UserRepository;
use Bitrix\Timeman\V2\Internal\Service\AccessService;
use Bitrix\Timeman\V2\Internal\Service\FullReportFacade;
use Bitrix\Timeman\V2\Internal\Service\FullReportService;
use Bitrix\Timeman\V2\Internal\Service\FullReportUserService;
use Bitrix\Timeman\V2\Internal\Service\NameService;
use Bitrix\Timeman\V2\Internal\Service\PhotoService;
use Bitrix\Timeman\V2\Internal\Service\RecordIntentService;
use Bitrix\Timeman\V2\Internal\Service\RecordService;
use Bitrix\Timeman\V2\Internal\Service\ReportText\ReportTextMarkupMerger;
use Bitrix\Timeman\V2\Internal\Service\ReportTextNormalizerService;
use Bitrix\Timeman\V2\Internal\Service\ScheduledActionService;
use Bitrix\Timeman\V2\Internal\Service\UserService;

class Container extends AbstractContainer
{
	public function getUserAutomaticModeConfigurationResolver(): UserAutomaticModeConfigurationResolver
	{
		return $this->get(UserAutomaticModeConfigurationResolver::class);
	}

	public function getRecordRepository(): RecordRepository
	{
		return $this->get(RecordRepository::class);
	}

	public function getReportRepository(): ReportRepository
	{
		return $this->get(ReportRepository::class);
	}

	public function getFullReportService(): FullReportService
	{
		return $this->get(FullReportService::class);
	}

	public function getFullReportRepository(): FullReportRepository
	{
		return $this->get(FullReportRepository::class);
	}

	public function getScheduledActionService(): ScheduledActionService
	{
		return $this->get(ScheduledActionService::class);
	}

	public function getFullReportFacade(): FullReportFacade
	{
		return $this->get(FullReportFacade::class);
	}

	public function getUserRepository(): UserRepository
	{
		return $this->get(UserRepository::class);
	}

	public function getFileRepository(): FileRepository
	{
		return $this->get(FileRepository::class);
	}

	public function getInMemoryUserRepository(): InMemoryUserRepository
	{
		return $this->get(InMemoryUserRepository::class);
	}

	public function getFileMapper(): FileMapper
	{
		return $this->get(FileMapper::class);
	}

	public function getUserMapper(): UserMapper
	{
		return $this->get(UserMapper::class);
	}

	public function getPhotoService(): PhotoService
	{
		return $this->get(PhotoService::class);
	}

	public function getNameService(): NameService
	{
		return $this->get(NameService::class);
	}

	public function getUserService(): UserService
	{
		return $this->get(UserService::class);
	}

	public function getFullReportUserService(): FullReportUserService
	{
		return $this->get(FullReportUserService::class);
	}

	public function getRecordService(): RecordService
	{
		return $this->get(RecordService::class);
	}

	public function getRecordIntentStateRepository(): RecordIntentStateRepository
	{
		return $this->get(RecordIntentStateRepository::class);
	}

	public function getRecordIntentService(): RecordIntentService
	{
		return $this->get(RecordIntentService::class);
	}

	public function getScheduleRepository(): ScheduleRepository
	{
		return $this->get(ScheduleRepository::class);
	}

	public function getShiftRepository(): ShiftRepository
	{
		return $this->get(ShiftRepository::class);
	}

	public function getReportTextNormalizerService(): ReportTextNormalizerService
	{
		return $this->get(ReportTextNormalizerService::class);
	}

	public function getReportTextMarkupMerger(): ReportTextMarkupMerger
	{
		$merger = $this->get(ReportTextMarkupMerger::class);
		if (!$merger instanceof ReportTextMarkupMerger)
		{
			throw new ObjectNotFoundException(
				'Service `' . ReportTextMarkupMerger::class . '` resolves to another class',
			);
		}

		return $merger;
	}

	public function getFullReportLivefeedService(): FullReportLivefeedService
	{
		return $this->get(FullReportLivefeedService::class);
	}

	public function getForumCommentReader(): CommentReader
	{
		$reader = $this->get(CommentReader::class);
		if (!$reader instanceof CommentReader)
		{
			throw new ObjectNotFoundException('Service `' . CommentReader::class . '` resolves to another class');
		}

		return $reader;
	}

	public function getAccessService(): AccessService
	{
		return $this->get(AccessService::class);
	}

	// The legacy worktime repository, resolved through the composition root instead of the legacy
	// dependency manager, so v2 code depends on the repository alone.
	public function getLegacyWorktimeRepository(): WorktimeRepository
	{
		return $this->get(WorktimeRepository::class);
	}
}
