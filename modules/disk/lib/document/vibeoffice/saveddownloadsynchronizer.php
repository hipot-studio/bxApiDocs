<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice;

use Bitrix\Disk\Document\Models\DocumentSession;
use Bitrix\Disk\Document\Vibeoffice\Models\DocumentStateTable;
use Bitrix\Disk\Document\Vibeoffice\Webhook\DeliveryTable;
use Bitrix\Disk\File;
use Bitrix\Disk\Internal\Access\DownloadAccess;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\Result;

/** @internal */
final class SavedDownloadSynchronizer
{
	/** Success confirms fresh content, or the absence of a relevant edit. */
	public function synchronize(File $file): Result
	{
		try
		{
			$fileId = (int)$file->getRealObjectId();
			$hasEditSession = false;
			foreach ((new SavedEditSessionSelector())->iterate($fileId) as $session)
			{
				$hasEditSession = true;
				break;
			}

			$save = self::readOnPrimary(static fn() => DocumentStateTable::queryWithDeferredTrashSaves()
				->registerRuntimeField(new ExpressionField('DEFERRED_ID', 'MAX(%s)', ['DEFERRED_TRASH_SAVE.ID']))
				->registerRuntimeField(new ExpressionField(
					'FILE_IN_TRASH',
					"MAX(CASE WHEN %s = '" . DeliveryTable::REASON_FILE_IN_TRASH . "' THEN 1 ELSE 0 END)",
					['DEFERRED_TRASH_SAVE.REASON'],
				))
				->registerRuntimeField(new ExpressionField('CONTENT_VERSION', 'MAX(%s)', ['EXPECTED_CONTENT_VERSION']))
				->setSelect(['DEFERRED_ID', 'FILE_IN_TRASH', 'CONTENT_VERSION'])
				->where('OBJECT_ID', $fileId)
				->where('VERSION_ID', 0)
				->where('SESSION_TYPE', DocumentSession::TYPE_EDIT)
				->where('KEY_MODE', HostDocumentKey::MODE_STABLE)
				->fetch()
			);
			if (
				(int)$save['FILE_IN_TRASH'] === 1
				|| ($save['DEFERRED_ID'] !== null
					&& self::readOnPrimary(static fn(): bool => File::loadById($fileId)?->isDeleted() !== false))
			)
			{
				return (new Result())->addError(new Error(
					'Could not download document.', SavedContentSynchronizer::ERROR_TIMEOUT,
				));
			}

			if ($hasEditSession)
			{
				$result = (new SavedContentSynchronizer())->synchronize($file, allowMissingSaveOwner: true);
				if (!$result->isSuccess())
				{
					return $result;
				}
				if (($result->getData()['savingInProgress'] ?? null) !== false)
				{
					return (new Result())->addError(new Error(
						'Could not download document.', SavedContentSynchronizer::ERROR_TIMEOUT,
					));
				}
			}

			$synchronized = $hasEditSession
				|| $save['DEFERRED_ID'] !== null
				|| (int)$save['CONTENT_VERSION'] > (int)$file->getRealObject()?->getGlobalContentVersion();
			if ($synchronized)
			{
				ServiceLocator::getInstance()->get(DownloadAccess::class)->invalidateObjectOption($fileId);
			}

			return (new Result())->setData(['synchronized' => $synchronized]);
		}
		catch (\Throwable)
		{
			return (new Result())->addError(new Error(
				'Could not download document.', SavedContentSynchronizer::ERROR_UNKNOWN_OUTCOME,
			));
		}
	}

	public static function readOnPrimary(callable $read): mixed
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			return $read();
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}
}
