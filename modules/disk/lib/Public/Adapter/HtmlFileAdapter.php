<?php

declare(strict_types=1);

namespace Bitrix\Disk\Public\Adapter;

use Bitrix\Disk\File;
use Bitrix\Disk\Internal\Service\HtmlEditor\AiLockService;
use Bitrix\Disk\Internal\Service\HtmlEditor\AvailabilityService;
use Bitrix\Disk\Internal\Service\HtmlEditor\SaveService;
use Bitrix\Disk\Internal\Service\HtmlEditor\SessionService;
use Bitrix\Disk\Internal\Service\HtmlEditor\StoredHtmlReader;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\VisualEditor\Public\Adapter\EditorAdapterInterface;
use Bitrix\VisualEditor\Public\Adapter\EditorCapabilities;
use Bitrix\VisualEditor\Public\Adapter\EditorCapabilitiesInterface;

final class HtmlFileAdapter implements EditorAdapterInterface, EditorCapabilitiesInterface
{
	private const PATH = 'index.html';
	private const MAX_OPS = 500;

	/**
	 * Returns the server policy matching the SDK operation limit.
	 *
	 * @param array $context
	 * @return EditorCapabilities
	 */
	public function getCapabilities(array $context): EditorCapabilities
	{
		return new EditorCapabilities(maxOps: self::MAX_OPS);
	}

	public function list(array $context): Result
	{
		$resolved = $this->resolve($context);
		if (!$resolved->isSuccess())
		{
			return $resolved;
		}

		return (new Result())->setData(['paths' => [self::PATH], 'truncated' => false]);
	}

	public function read(array $context, string $path): Result
	{
		if ($path !== self::PATH)
		{
			return $this->error('access_denied');
		}
		$resolved = $this->resolve($context);
		if (!$resolved->isSuccess())
		{
			return $resolved;
		}
		return $this->localizeErrors((new StoredHtmlReader())->read($resolved->getData()['file']));
	}

	public function save(array $context, array $changeSet): Result
	{
		$path = $changeSet['path'] ?? null;
		$content = $changeSet['content'] ?? null;
		$baseVersion = $changeSet['baseVersion'] ?? null;
		if ($path !== self::PATH || !is_string($content))
		{
			return $this->error('access_denied');
		}
		if (!is_string($baseVersion) || preg_match('/^[0-9a-f]{12}$/D', $baseVersion) !== 1)
		{
			return $this->error('content_version_conflict');
		}
		$resolved = $this->resolveContext($context);
		if (!$resolved->isSuccess())
		{
			return $resolved;
		}
		$data = $resolved->getData();

		$result = (new SaveService())->saveHtml(
			$data['file'],
			$data['userId'],
			$data['sessionHash'],
			$content,
			$baseVersion,
			$data['attachedObjectId'],
			$data['uniqueCode'],
		);
		if ($result->getError()?->getCode() === AiLockService::ERROR_LOCKED)
		{
			return $this->error('file_locked');
		}

		return $this->localizeErrors($result);
	}

	private function resolve(array $context): Result
	{
		$resolved = $this->resolveContext($context);
		if (!$resolved->isSuccess())
		{
			return $resolved;
		}

		$data = $resolved->getData();
		if ($data['uniqueCode'] !== null && !AvailabilityService::matchesUniqueCode($data['file'], $data['uniqueCode']))
		{
			return $this->error('access_denied');
		}
		$securityContext = (new AvailabilityService())->getFreshSecurityContext(
			$data['file'],
			$data['userId'],
			$data['uniqueCode'] !== null,
		);
		if ($securityContext === null)
		{
			return $this->error('access_denied');
		}
		$active = (new SessionService())->resolveActive(
			$data['file'],
			$securityContext,
			$data['sessionHash'],
			$data['attachedObjectId'],
			$data['uniqueCode'] !== null,
		);

		return $active->isSuccess() ? $resolved : $this->localizeErrors($active);
	}

	private function resolveContext(array $context): Result
	{
		$fileId = $context['fileId'] ?? null;
		$attachedObjectId = $context['attachedObjectId'] ?? null;
		$uniqueCode = $context['uniqueCode'] ?? null;
		$sessionHash = $context['sessionHash'] ?? null;
		$userId = (int)CurrentUser::get()->getId();
		if (
			!is_int($fileId) || $fileId <= 0
			|| ($attachedObjectId !== null && (!is_int($attachedObjectId) || $attachedObjectId <= 0))
			|| ($uniqueCode !== null && (!is_string($uniqueCode) || $uniqueCode === ''))
			|| !is_string($sessionHash) || $sessionHash === ''
			|| $userId <= 0
		)
		{
			return $this->error('access_denied');
		}
		$file = File::loadById($fileId);
		$realFile = $file?->getRealObject();
		if (!$realFile instanceof File)
		{
			return $this->error('access_denied');
		}
		return (new Result())->setData([
			'file' => $realFile,
			'userId' => $userId,
			'sessionHash' => $sessionHash,
			'attachedObjectId' => $attachedObjectId,
			'uniqueCode' => $uniqueCode,
		]);
	}

	private function error(string $code): Result
	{
		return $this->localizeErrors((new Result())->addError(new Error($code, $code)));
	}

	private function localizeErrors(Result $result): Result
	{
		if ($result->isSuccess())
		{
			return $result;
		}

		$localized = (new Result())->setData($result->getData());
		foreach ($result->getErrors() as $error)
		{
			$key = match ($error->getCode())
			{
				'access_denied' => 'ACCESS_DENIED',
				'file_locked', AiLockService::ERROR_LOCKED => 'FILE_LOCKED',
				'content_too_large' => 'CONTENT_TOO_LARGE',
				'content_version_conflict' => 'CONTENT_CHANGED',
				'session_expired' => 'SESSION_EXPIRED',
				'personal_quota_exceeded' => 'QUOTA_EXCEEDED',
				'format_restricted' => 'FORMAT_RESTRICTED',
				'historical_version_not_editable' => 'HISTORICAL_VERSION',
				default => 'GENERAL',
			};
			$localized->addError(new Error(
				Loc::getMessage('DISK_HTML_FILE_ADAPTER_ERROR_' . $key),
				$error->getCode(),
				$error->getCustomData(),
			));
		}

		return $localized;
	}
}
