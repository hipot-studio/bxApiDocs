<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\Mailbox\Avatar;

use Bitrix\Mail\Access\MailboxAccessController;
use Bitrix\Mail\Access\Model\MailboxModel;
use Bitrix\Mail\Helper\Config\Feature;
use Bitrix\Mail\Helper\MailboxAccess;
use Bitrix\Mail\Internal\Service\Avatar\AvatarImageProcessor;
use Bitrix\Mail\Internals\MailboxAvatarResourceTable;
use Bitrix\Mail\MailboxTable;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Engine\UrlManager;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

final class AvatarService
{
	public const ERROR_VERSION_CONFLICT = 'MAIL_AVATAR_VERSION_CONFLICT';

	/** Operations that leave the mailbox with an image of its own. */
	private const IMAGE_KEPT_OPERATIONS = [
		AvatarChange::OPERATION_REPLACE,
		AvatarChange::OPERATION_PROVIDER,
		AvatarChange::OPERATION_DETACH,
	];

	/**
	 * Seconds the check behind the button may take, the renewal of the token, the profile and the download
	 * together: the user waits for it, so it ends by the deadline a run of the agent has as well.
	 */
	public const REFRESH_TIME_BUDGET = 30;

	private const ACCESS_READ = 'read';
	private const ACCESS_EDIT = 'edit';
	private const ACCESS_CHANGE = 'change';

	private readonly UrlManager $urlManager;
	private \Closure $readMailbox;
	private \Closure $checkAccess;
	private \Closure $readResource;
	private \Closure $applyResources;
	private readonly ProviderAvatarRefresher $refresher;

	public function __construct(
		private readonly AvatarResourceService $resources = new AvatarResourceService(),
		?UrlManager $urlManager = null,
		?\Closure $readMailbox = null,
		?\Closure $checkAccess = null,
		?\Closure $readResource = null,
		?\Closure $applyResources = null,
		?ProviderAvatarRefresher $refresher = null,
	)
	{
		$this->urlManager = $urlManager ?? UrlManager::getInstance();
		$this->readMailbox = $readMailbox ?? static fn(int $mailboxId, array $select): array|false
			=> MailboxTable::query()->setSelect($select)->where('ID', $mailboxId)->fetch();
		$this->checkAccess = $checkAccess ?? static fn(int $mailboxId, string $question, array $mailbox): bool
			=> self::hasAccess($mailboxId, $question, $mailbox);
		$this->readResource = $readResource ?? static fn(int $resourceId, int $mailboxId): array|false
			=> MailboxAvatarResourceTable::query()
				->setSelect(['FILE_ID', 'SOURCE'])
				->where('ID', $resourceId)
				->where('MAILBOX_ID', $mailboxId)
				->fetch()
		;
		$this->applyResources = $applyResources
			?? fn(array $mailbox, AvatarChange $change, ?int $resourceId): Result
				=> $this->resources->applyWithinTransaction($mailbox, $change, $resourceId)
		;
		$this->refresher = $refresher ?? new ProviderAvatarRefresher($this->resources);
	}

	/** The callback owns its transaction and returns only after commit or rollback. */
	public function save(int $mailboxId, AvatarChange $change, callable $save): Result
	{
		if (!Feature::isMailboxAvatarAvailable())
		{
			return $this->failure(AvatarResourceService::ERROR_NOT_SUPPORTED);
		}

		$resourceId = null;
		$committed = false;
		try
		{
			$mailbox = ($this->readMailbox)(
				$mailboxId,
				['ID', 'USER_ID', 'ACTIVE', 'SERVER_TYPE', 'AVATAR_REVISION'],
			);
			$access = $this->checkChange($mailbox ?: [], $change);
			if (!$access->isSuccess())
			{
				return $access;
			}
			$prepared = match ($change->operation)
			{
				AvatarChange::OPERATION_REPLACE => $this->resources->prepare($mailboxId, $change->uploadToken),
				AvatarChange::OPERATION_PROVIDER
					=> $this->resources->prepareFromProvider($mailboxId, $change->expectedAccount),
				default => null,
			};
			if ($prepared !== null)
			{
				if (!$prepared->isSuccess())
				{
					return self::localizeErrors($prepared);
				}
				$resourceId = $prepared->getData()['resourceId'];
			}
			$result = $save($resourceId);
			$committed = $result->isSuccess();

			return self::localizeErrors($result);
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);

			return self::localizeErrors($this->failure(AvatarResourceService::ERROR_SAVE_FAILED));
		}
		finally
		{
			if (!$committed && $resourceId !== null)
			{
				try
				{
					$this->resources->cleanup($resourceId, discardPending: true);
				}
				catch (\Throwable $exception)
				{
					Application::getInstance()->getExceptionHandler()->writeToLog($exception);
				}
			}
		}
	}

	public function checkChange(array $mailbox, AvatarChange $change): Result
	{
		if (!self::isOperationAvailable($change->operation))
		{
			return self::localizeErrors($this->failure(AvatarResourceService::ERROR_NOT_SUPPORTED));
		}

		$mailboxId = (int)($mailbox['ID'] ?? 0);
		if (!($this->checkAccess)($mailboxId, self::ACCESS_CHANGE, $mailbox))
		{
			return self::localizeErrors($this->failure(AvatarResourceService::ERROR_ACCESS_DENIED));
		}
		if (!$this->isSupported($mailbox))
		{
			return self::localizeErrors($this->failure(AvatarResourceService::ERROR_NOT_SUPPORTED));
		}
		if ((int)$mailbox['AVATAR_REVISION'] !== $change->expectedRevision)
		{
			return self::localizeErrors($this->failure(self::ERROR_VERSION_CONFLICT));
		}

		return new Result();
	}

	/**
	 * Checks the imported picture against the account right away, for the one who may change the mailbox:
	 * the rights of a change, the revision the form has shown and a picture that came from the provider are
	 * answered before the provider is asked. The check itself is the one of the background agent.
	 *
	 * @return Result data: the state of get() and 'refresh' => updated|unchanged|removed
	 */
	public function refresh(int $mailboxId, int $expectedRevision): Result
	{
		if (!Feature::isMailboxProviderAvatarAvailable())
		{
			return self::localizeErrors($this->failure(AvatarResourceService::ERROR_NOT_SUPPORTED));
		}

		try
		{
			$mailbox = ($this->readMailbox)(
				$mailboxId,
				['ID', 'USER_ID', 'ACTIVE', 'SERVER_TYPE', 'AVATAR_RESOURCE_ID', 'AVATAR_REVISION'],
			) ?: [];
			if (!($this->checkAccess)((int)($mailbox['ID'] ?? 0), self::ACCESS_CHANGE, $mailbox))
			{
				return self::localizeErrors($this->failure(AvatarResourceService::ERROR_ACCESS_DENIED));
			}
			if (!$this->isSupported($mailbox))
			{
				return self::localizeErrors($this->failure(AvatarResourceService::ERROR_NOT_SUPPORTED));
			}
			if ((int)$mailbox['AVATAR_REVISION'] !== $expectedRevision)
			{
				return self::localizeErrors($this->failure(self::ERROR_VERSION_CONFLICT));
			}
			if (!$this->hasProviderImage($mailbox))
			{
				return self::localizeErrors($this->failure(AvatarChange::ERROR_INVALID_CHANGE));
			}

			$refreshed = $this->refresher->refresh(
				$mailboxId,
				$expectedRevision,
				ProviderRequestDeadline::in(self::REFRESH_TIME_BUDGET),
			);
			if (!$refreshed->isSuccess())
			{
				return self::localizeErrors(match ($refreshed->getData()['outcome'] ?? null)
				{
					ProviderAvatarRefresher::OUTCOME_BUSY => $this->failure(ProviderAvatarLocator::ERROR_UNAVAILABLE),
					ProviderAvatarRefresher::OUTCOME_SUPERSEDED => $this->failure(self::ERROR_VERSION_CONFLICT),
					default => $this->ownErrors($refreshed),
				});
			}

			$state = $this->get($mailboxId);
			if (!$state->isSuccess())
			{
				return self::localizeErrors($state);
			}

			return (new Result())->setData($state->getData() + ['refresh' => $refreshed->getData()['outcome']]);
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);

			return self::localizeErrors($this->failure(AvatarResourceService::ERROR_SAVE_FAILED));
		}
	}

	/** Call after existing settings writes and locks, within their transaction. */
	public function applyWithinTransaction(
		array $mailbox,
		AvatarChange $change,
		?int $resourceId,
		array &$afterCommit,
	): Result
	{
		$checked = $this->checkChange($mailbox, $change);
		if (!$checked->isSuccess())
		{
			return $checked;
		}
		$applied = ($this->applyResources)($mailbox, $change, $resourceId);
		if (!$applied->isSuccess())
		{
			return self::localizeErrors($applied);
		}
		$mailboxId = (int)$mailbox['ID'];
		$previousId = $applied->getData()['previousResourceId'];
		$revision = $applied->getData()['revision'];
		$hasAvatar = in_array($change->operation, self::IMAGE_KEPT_OPERATIONS, true);
		$afterCommit[] = static function () use ($mailboxId): void {
			MailboxTable::cleanRuntimeFullRowCachesByMailboxId($mailboxId);
			MailboxTable::getEntity()->cleanCache();
		};
		if ($previousId > 0)
		{
			$afterCommit[] = fn () => $this->resources->cleanup($previousId);
		}

		return (new Result())->setData(['avatar' => [
			'mailboxId' => $mailboxId,
			'revision' => $revision,
			'hasAvatar' => $hasAvatar,
			'url' => $hasAvatar ? $this->urlManager->create('mail.api.mailboxavatar.view', [
				'mailboxId' => $mailboxId,
				'revision' => $revision,
			])->getUri() : null,
			'source' => self::sourceAfter($change->operation),
			'supported' => true,
			'canEdit' => true,
		]]);
	}

	public static function localizeErrors(Result $result): Result
	{
		if ($result->isSuccess())
		{
			return $result;
		}
		Loc::loadMessages(dirname(__DIR__, 4) . '/controller/mailboxavatar.php');
		$localized = (new Result())->setData($result->getData());
		foreach ($result->getErrors() as $error)
		{
			$code = $error->getCode();
			$localized->addError(is_string($code) && str_starts_with($code, 'MAIL_AVATAR_')
				? new Error(Loc::getMessage($code) ?? $error->getMessage(), $code, $error->getCustomData())
				: $error);
		}

		return $localized;
	}

	public function get(int $mailboxId): Result
	{
		if (!Feature::isMailboxAvatarAvailable())
		{
			return $this->failure(AvatarResourceService::ERROR_NOT_SUPPORTED);
		}

		try
		{
			$mailboxResult = $this->getReadableMailbox($mailboxId);
			if (!$mailboxResult->isSuccess())
			{
				return $mailboxResult;
			}

			$mailbox = $mailboxResult->getData()['mailbox'];
			$supported = $this->isSupported($mailbox);
			$hasAvatar = (int)$mailbox['AVATAR_RESOURCE_ID'] > 0;
			$revision = (int)$mailbox['AVATAR_REVISION'];
			$image = $supported && $hasAvatar
				? $this->findImage($mailbox)
				: ['file' => null, 'source' => MailboxAvatarResourceTable::SOURCE_MANUAL]
			;
			$file = $image['file'];
			$url = null;
			if ($file !== null && $this->isImageStored($file))
			{
				$url = $this->urlManager->create('mail.api.mailboxavatar.view', [
					'mailboxId' => $mailboxId,
					'revision' => $revision,
				])->getUri();
			}

			return (new Result())->setData([
				'mailboxId' => $mailboxId,
				'revision' => $revision,
				'hasAvatar' => $hasAvatar,
				'url' => $url,
				'source' => $image['source'],
				'supported' => $supported,
				'canEdit' => $supported && ($this->checkAccess)($mailboxId, self::ACCESS_EDIT, $mailbox),
			]);
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);

			return $this->failure(AvatarResourceService::ERROR_SAVE_FAILED);
		}
	}

	/** @return array<int, array{mailboxId: int, revision: int, url: ?string}> */
	public function getDisplayData(array $mailboxIds): array
	{
		// The image behind the URL is served only while the feature is on, so a disabled feature gives
		// out no URL at all instead of one every consumer would request in vain.
		if (!Feature::isMailboxAvatarAvailable())
		{
			return [];
		}

		$mailboxIds = array_values(array_unique(array_filter(
			array_map('intval', $mailboxIds),
			static fn (int $mailboxId): bool => $mailboxId > 0,
		)));
		$userId = (int)CurrentUser::get()?->getId();
		if ($mailboxIds === [] || $userId <= 0)
		{
			return [];
		}

		$models = MailboxModel::createFromIds($mailboxIds);
		if ($models === [])
		{
			return [];
		}

		$accessibleMailboxIds = MailboxAccessController::getInstance($userId)->withMailboxBatch(
			$models,
			static function () use ($models): array {
				$accessibleMailboxIds = [];
				foreach (array_keys($models) as $mailboxId)
				{
					if (MailboxAccess::hasCurrentUserAnyAccessToMailbox((int)$mailboxId))
					{
						$accessibleMailboxIds[] = (int)$mailboxId;
					}
				}

				return $accessibleMailboxIds;
			},
		);
		if ($accessibleMailboxIds === [])
		{
			return [];
		}

		$mailboxRows = MailboxTable::query()
			->setSelect(['ID', 'AVATAR_RESOURCE_ID', 'AVATAR_REVISION'])
			->whereIn('ID', $accessibleMailboxIds)
			->where('ACTIVE', 'Y')
			->where('SERVER_TYPE', 'imap')
			->fetchAll()
		;
		$mailboxes = [];
		$resourceIds = [];
		foreach ($mailboxRows as $mailbox)
		{
			$mailboxId = (int)$mailbox['ID'];
			$resourceId = (int)$mailbox['AVATAR_RESOURCE_ID'];
			$mailboxes[$mailboxId] = $mailbox;
			if ($resourceId > 0)
			{
				$resourceIds[] = $resourceId;
			}
		}

		$resources = [];
		if ($resourceIds !== [])
		{
			$resourceRows = MailboxAvatarResourceTable::query()
				->setSelect(['ID', 'MAILBOX_ID'])
				->whereIn('ID', array_values(array_unique($resourceIds)))
				->fetchAll()
			;
			foreach ($resourceRows as $resource)
			{
				$resources[(int)$resource['ID']] = (int)$resource['MAILBOX_ID'];
			}
		}

		$result = [];
		foreach ($mailboxIds as $mailboxId)
		{
			if (!isset($mailboxes[$mailboxId]))
			{
				continue;
			}

			$mailbox = $mailboxes[$mailboxId];
			$resourceId = (int)$mailbox['AVATAR_RESOURCE_ID'];
			$revision = (int)$mailbox['AVATAR_REVISION'];
			$hasResource = $resourceId > 0 && ($resources[$resourceId] ?? 0) === $mailboxId;
			$result[$mailboxId] = [
				'mailboxId' => $mailboxId,
				'revision' => $revision,
				'url' => $hasResource
					? $this->urlManager->create('mail.api.mailboxavatar.view', [
						'mailboxId' => $mailboxId,
						'revision' => $revision,
					])->getUri()
					: null,
			];
		}

		return $result;
	}

	public function getImage(int $mailboxId, int $revision): Result
	{
		if (!Feature::isMailboxAvatarAvailable())
		{
			return $this->failure(AvatarResourceService::ERROR_NOT_SUPPORTED);
		}

		try
		{
			$mailboxResult = $this->getReadableMailbox($mailboxId);
			if (!$mailboxResult->isSuccess())
			{
				return $mailboxResult;
			}

			$mailbox = $mailboxResult->getData()['mailbox'];
			if (!$this->isSupported($mailbox))
			{
				return $this->failure(AvatarResourceService::ERROR_NOT_SUPPORTED);
			}
			if ($revision < 0 || $revision !== (int)$mailbox['AVATAR_REVISION'])
			{
				return $this->failure(self::ERROR_VERSION_CONFLICT);
			}

			$file = $this->findImage($mailbox)['file'];
			$image = $file === null ? null : $this->openImageFile($file);
			if ($image === null)
			{
				return $this->failure(AvatarImageProcessor::ERROR_IMAGE_INVALID);
			}

			$content = @file_get_contents($image['path'], false, null, 0, AvatarImageProcessor::MAX_FILE_SIZE + 1);
			if (
				!is_string($content)
				|| strlen($content) !== $image['size']
				|| strlen($content) > AvatarImageProcessor::MAX_FILE_SIZE
				|| !str_starts_with($content, "\x89PNG\r\n\x1a\n")
			)
			{
				return $this->failure(AvatarImageProcessor::ERROR_IMAGE_INVALID);
			}

			return (new Result())->setData(['content' => $content]);
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);

			return $this->failure(AvatarImageProcessor::ERROR_IMAGE_INVALID);
		}
	}

	private function getReadableMailbox(int $mailboxId): Result
	{
		if (!($this->checkAccess)($mailboxId, self::ACCESS_READ, []))
		{
			return $this->failure(AvatarResourceService::ERROR_ACCESS_DENIED);
		}

		$mailbox = ($this->readMailbox)(
			$mailboxId,
			['ID', 'ACTIVE', 'SERVER_TYPE', 'AVATAR_RESOURCE_ID', 'AVATAR_REVISION'],
		);
		if (!$mailbox)
		{
			return $this->failure(AvatarResourceService::ERROR_ACCESS_DENIED);
		}

		return (new Result())->setData(['mailbox' => $mailbox]);
	}

	private function isSupported(array $mailbox): bool
	{
		return Feature::isMailboxAvatarAvailable()
			&& $mailbox['ACTIVE'] === 'Y'
			&& $mailbox['SERVER_TYPE'] === 'imap'
		;
	}

	/**
	 * The row behind the image answers two questions at once: the file the mailbox picture is stored in and
	 * where that picture came from. A mailbox without a readable row has a manual image as far as the answer
	 * of the service goes.
	 *
	 * @return array{file: ?array, source: string}
	 */
	private function findImage(array $mailbox): array
	{
		$manual = ['file' => null, 'source' => MailboxAvatarResourceTable::SOURCE_MANUAL];
		$resourceId = (int)$mailbox['AVATAR_RESOURCE_ID'];
		if ($resourceId <= 0)
		{
			return $manual;
		}

		try
		{
			$resource = ($this->readResource)($resourceId, (int)$mailbox['ID']);
			if (!is_array($resource))
			{
				return $manual;
			}
			$source = ($resource['SOURCE'] ?? '') === MailboxAvatarResourceTable::SOURCE_PROVIDER
				? MailboxAvatarResourceTable::SOURCE_PROVIDER
				: MailboxAvatarResourceTable::SOURCE_MANUAL
			;
			$fileId = (int)($resource['FILE_ID'] ?? 0);
			$file = $fileId > 0 ? \CFile::getFileArray($fileId) : false;
			if (
				!is_array($file)
				|| (int)$file['ID'] !== $fileId
				|| $file['MODULE_ID'] !== 'mail'
				|| $file['CONTENT_TYPE'] !== 'image/png'
				|| (int)$file['FILE_SIZE'] <= 0
				|| (int)$file['FILE_SIZE'] > AvatarImageProcessor::MAX_FILE_SIZE
			)
			{
				return ['file' => null, 'source' => $source];
			}

			return ['file' => $file, 'source' => $source];
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);

			return $manual;
		}
	}

	private function hasProviderImage(array $mailbox): bool
	{
		$resourceId = (int)$mailbox['AVATAR_RESOURCE_ID'];
		$resource = $resourceId > 0 ? ($this->readResource)($resourceId, (int)$mailbox['ID']) : false;

		return is_array($resource) && ($resource['SOURCE'] ?? null) === MailboxAvatarResourceTable::SOURCE_PROVIDER;
	}

	/** The import and the detachment ride on a flag of their own; the other operations need only the image. */
	private static function isOperationAvailable(string $operation): bool
	{
		return match ($operation)
		{
			AvatarChange::OPERATION_PROVIDER, AvatarChange::OPERATION_DETACH
				=> Feature::isMailboxProviderAvatarAvailable(),
			default => true,
		};
	}

	/** Only the imported picture keeps a provider behind it: a detached one is manual from that moment on. */
	private static function sourceAfter(string $operation): string
	{
		return $operation === AvatarChange::OPERATION_PROVIDER
			? MailboxAvatarResourceTable::SOURCE_PROVIDER
			: MailboxAvatarResourceTable::SOURCE_MANUAL
		;
	}

	private static function hasAccess(int $mailboxId, string $question, array $mailbox): bool
	{
		if ($question === self::ACCESS_EDIT)
		{
			return MailboxAccess::hasCurrentUserAccessToEditMailbox($mailboxId);
		}
		if ($mailboxId <= 0 || (int)CurrentUser::get()?->getId() <= 0)
		{
			return false;
		}
		if ($question === self::ACCESS_READ)
		{
			return MailboxAccess::hasCurrentUserAnyAccessToMailbox($mailboxId);
		}

		return (
				!Feature::isMailboxGridAvailable()
				|| MailboxModel::createFromId($mailboxId)->getOwnerId() === (int)($mailbox['USER_ID'] ?? 0)
			)
			&& MailboxAccess::hasCurrentUserAccessToEditMailbox($mailboxId)
		;
	}

	private function isImageStored(array $file): bool
	{
		try
		{
			$handlerId = (int)($file['HANDLER_ID'] ?? 0);
			if ($handlerId > 0)
			{
				return Loader::includeModule('clouds') && $this->isBucketObjectStored($handlerId, $file);
			}

			$path = self::localPath($file);
			clearstatcache(true, $path);

			return is_file($path) && is_readable($path) && @filesize($path) === (int)$file['FILE_SIZE'];
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);

			return false;
		}
	}

	/**
	 * FileExists asks the service for the object headers without moving the body, and answers with
	 * one of three things: the length of the object, true when the object is there but the answer
	 * carries no usable length (200 without Content-Length, or a partial 206), false when it is not.
	 */
	private function isBucketObjectStored(int $handlerId, array $file): bool
	{
		$bucket = new \CCloudStorageBucket($handlerId);
		if (!$bucket->Init())
		{
			return false;
		}

		$storedSize = $bucket->FileExists('/' . $file['SUBDIR'] . '/' . $file['FILE_NAME']);
		if (is_numeric($storedSize))
		{
			return (int)$storedSize === (int)$file['FILE_SIZE'];
		}

		// Without a length nothing contradicts the row; the bytes are checked by the protected view.
		return $storedSize !== false;
	}

	private function openImageFile(array $file): ?array
	{
		$fileArray = \CFile::makeFileArray((int)$file['ID']);
		$path = is_array($fileArray) ? ($fileArray['tmp_name'] ?? null) : null;
		if (!is_string($path) || $path === '' || !is_file($path) || !is_readable($path))
		{
			return null;
		}

		clearstatcache(true, $path);
		$size = @filesize($path);
		if (!is_int($size) || $size !== (int)$file['FILE_SIZE'] || $size > AvatarImageProcessor::MAX_FILE_SIZE)
		{
			return null;
		}

		return ['path' => $path, 'size' => $size];
	}

	private static function localPath(array $file): string
	{
		$path = Application::getDocumentRoot() . '/' . Option::get('main', 'upload_dir', 'upload')
			. '/' . $file['SUBDIR'] . '/' . $file['FILE_NAME'];

		return \CBXVirtualIo::GetInstance()->GetPhysicalName(preg_replace('#[\\\\/]+#', '/', $path));
	}

	/**
	 * A failed write of the settings transaction answers with codes of its own, which no phrase of the image names:
	 * the user is told the image was not saved.
	 */
	private function ownErrors(Result $result): Result
	{
		$own = new Result();
		foreach ($result->getErrors() as $error)
		{
			$code = $error->getCode();
			$own->addError(
				is_string($code) && str_starts_with($code, 'MAIL_AVATAR_')
					? $error
					: new Error(AvatarResourceService::ERROR_SAVE_FAILED, AvatarResourceService::ERROR_SAVE_FAILED)
			);
		}

		return $own;
	}

	private function failure(string $code): Result
	{
		return (new Result())->addError(new Error($code, $code));
	}
}
