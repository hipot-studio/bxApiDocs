<?php

namespace Bitrix\VisualEditor\Internal\UseCase;

use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\VisualEditor\Internal\Service\Editor\ChangeSetProcessor;
use Bitrix\VisualEditor\Internal\Service\Editor\ChangeSetValidator;
use Bitrix\VisualEditor\Public\Adapter\AdapterRegistry;
use Bitrix\VisualEditor\Public\Adapter\EditorAdapterInterface;
use Bitrix\VisualEditor\Public\Adapter\EditorCapabilities;
use Bitrix\VisualEditor\Public\Adapter\EditorCapabilitiesInterface;
use Bitrix\VisualEditor\Public\Adapter\EditorRefusal;

final class SaveFile
{
	public function __construct(private readonly AdapterRegistry $registry = new AdapterRegistry())
	{
	}

	public function execute(string $adapterId, array $context, array $changeSet): Result
	{
		$adapter = $this->registry->get($adapterId);
		if ($adapter === null)
		{
			Loc::loadMessages(__DIR__ . '/ListFiles.php');

			return (new Result())->addError(new Error(
				Loc::getMessage('VISUALEDITOR_ADAPTER_NOT_FOUND'),
				'adapter-error',
			));
		}
		try
		{
			$capabilities = $this->getCapabilities($adapter, $context);
		}
		catch (\InvalidArgumentException|\TypeError|\ValueError)
		{
			return $this->writeRejected();
		}
		if (!is_string($changeSet['path'] ?? null))
		{
			return $this->writeRejected();
		}

		$validation = (new ChangeSetValidator())->validateEnvelope($changeSet, $capabilities);
		if (!$validation->isSuccess())
		{
			return $validation;
		}

		$read = $adapter->read($context, $changeSet['path']);
		if (!$read->isSuccess())
		{
			return $read;
		}
		$baseline = $read->getData()['content'] ?? null;
		if (!is_string($baseline))
		{
			Loc::loadMessages(__DIR__ . '/ReadFile.php');
			$message = (string)Loc::getMessage('VISUALEDITOR_READ_ERROR');

			return (new Result())->addError(new EditorRefusal($message, 'read-error', $message));
		}

		$processed = (new ChangeSetProcessor())->process($baseline, $changeSet, $capabilities);
		if (!$processed->isSuccess())
		{
			return $processed;
		}
		$data = $processed->getData();
		if ($capabilities->verifyBaseVersion && ($changeSet['version'] ?? null) !== $data['version'])
		{
			return $this->writeRejected();
		}
		$changeSet['content'] = $data['html'];
		$changeSet['version'] = $data['version'];
		unset($changeSet['contentBase64'], $changeSet['undo']);
		$saved = $adapter->save($context, $changeSet);
		if (!$saved->isSuccess())
		{
			return $saved;
		}

		return (new Result())->setData(['ok' => true, 'version' => $data['version']]);
	}

	private function writeRejected(): Result
	{
		Loc::loadMessages(__DIR__ . '/../Service/Editor/ChangeSetApplier.php');
		$message = (string)Loc::getMessage('VISUALEDITOR_CHANGESET_REJECTED');

		return (new Result())->addError(new EditorRefusal($message, 'write-rejected', $message));
	}

	private function getCapabilities(EditorAdapterInterface $adapter, array $context): EditorCapabilities
	{
		return $adapter instanceof EditorCapabilitiesInterface
			? $adapter->getCapabilities($context)
			: new EditorCapabilities();
	}
}
