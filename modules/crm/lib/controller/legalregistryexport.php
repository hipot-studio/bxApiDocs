<?php

declare(strict_types=1);

namespace Bitrix\Crm\Controller;

use Bitrix\Crm\V2\Public\Provider\LegalRegistry\ExportProvider;
use Bitrix\Crm\V2\Public\Entity\LegalRegistry\RegistryResult;
use Bitrix\Main;
use Bitrix\Main\Controller\Export;

/** Main export transport with CRM-owned admission and private download. */
final class LegalRegistryExport extends Export
{
	private const COMPONENT = 'bitrix:crm.legal.document.export';
	protected $module = 'crm';
	protected array $registryJob = [];
	protected string $registryLanguage = '';
	protected array $registryParameters = [];

	public function __construct(?Main\HttpRequest $request = null, private readonly ?int $userId = null)
	{
		parent::__construct($request);
	}

	protected function init(): void
	{
		foreach (['registryJob', 'registryLanguage', 'registryParameters'] as $field)
		{
			$this->keepFieldInProcess($field);
		}
		parent::init();
	}

	public function previewAction(array $settings): array
	{
		$result = (new ExportProvider())->preview($this->actorId(), $settings);

		return $this->envelope($result, ['count' => $result->getTotalCount()]);
	}

	public function startAction(array $settings, int $expectedCount): array
	{
		$provider = new ExportProvider();
		$result = $provider->start($this->actorId(), $settings, $expectedCount);
		if (!$result->isSuccess() || ($result->getData()['confirmationRequired'] ?? false))
		{
			return $this->envelope($result, $result->getData());
		}
		$job = $result->getData()['job'];
		$state = $provider->getAdapterState($this->actorId(), $job, true);
		if (!$state->isSuccess())
		{
			return $this->envelope($state);
		}
		try
		{
			$previous = $this->getProgressParameters();
			if (isset($previous['registryJob']) && is_array($previous['registryJob']))
			{
				$provider->cleanup($this->actorId(), $previous['registryJob']);
			}
			$this->registryJob = $job;
			$this->registryLanguage = Main\Localization\Loc::getCurrentLang() ?: 'en';
			$this->processToken = Main\Security\Random::getString(64);
			$this->exportType = $state->getData()['format'];
			$this->componentName = self::COMPONENT;
			$this->registryParameters = ['PROCESS_TOKEN' => $this->processToken];
			$this->componentParameters = $this->registryParameters;
			$this->filePath = $state->getData()['filePath'];
			$this->fileName = parent::generateExportFileName();
			$this->fileType = $this->getFileType();
			$this->processedItems = 0;
			$this->totalItems = $state->getData()['count'];
			$this->lastExportedId = 0;
			$this->pageSize = $this->getRowsPerPage();
			$this->isExportCompleted = false;
			$this->isNewProcess = false;
			$this->isComponentNameAdmitted = true;
			$this->fileSize = 0;
			$this->stepCount = 0;
			$this->timeStart = time();
			$pass = self::signExportParameters(self::COMPONENT, $this->registryParameters);
			$this->saveProgressParameters();

			return $this->envelope($result, [
				'confirmationRequired' => false,
				'count' => $this->totalItems,
				'processToken' => $this->processToken,
				'exportType' => $this->exportType,
				'componentName' => self::COMPONENT,
				'signedParameters' => $pass,
			]);
		}
		catch (\Throwable)
		{
			$provider->cleanup($this->actorId(), $job);

			return $this->envelope((new RegistryResult())->addError(new Main\Error('', 'STORAGE_ERROR')));
		}
	}

	public static function getExportControllerIdentity(): string
	{
		return 'bitrix:crm.api.legalRegistryExport';
	}

	public static function signExportParameters(string $componentName, array $parameters): string
	{
		if ($componentName !== self::COMPONENT)
		{
			throw new Main\ArgumentException('Component name is not allowed.');
		}

		return parent::signExportParameters($componentName, $parameters);
	}

	protected function getProgressParameterOptionName(): string
	{
		return 'crm_legal_registry_export';
	}

	protected function resolveComponentName(array $progressData): ?string
	{
		$name = parent::resolveComponentName($progressData);

		return $name === self::COMPONENT ? $name : null;
	}

	protected function decodeExportParameters(string $componentName, string $signedParameters): array
	{
		return Main\Component\ExportParameterSigner::unsign(
			$componentName, self::getExportControllerIdentity(), $signedParameters,
		) ?? [];
	}

	protected function checkCommonErrors($action): bool
	{
		$name = mb_strtolower($action->getName());
		if (in_array($name, ['preview', 'start'], true))
		{
			$format = $this->exportType;
			$this->exportType = self::EXPORT_TYPE_CSV;
			$allowed = $this->checkPrivateCommonErrors($action);
			$this->exportType = $format;

			return $allowed;
		}

		return $this->checkPrivateCommonErrors($action) && $this->admitJob();
	}

	private function checkPrivateCommonErrors(Main\Engine\Action $action): bool
	{
		// CRM private storage retains the native common guards without the cloud transport prerequisite.
		if (empty($this->module))
		{
			$this->addError(new Main\Error('Module Id property is not filled.'));
		}
		if (!Main\Loader::includeModule($this->module))
		{
			$this->addError(new Main\Error('Module ' . $this->module . ' is not included.'));
		}
		if (!$this->isComponentNameAdmitted
			&& in_array(mb_strtolower($action->getName()), [self::ACTION_EXPORT, self::ACTION_DISPATCHER], true))
		{
			$this->addError(new Main\Error(static::ADMISSION_ERROR_MESSAGE));
		}
		if (!in_array($this->exportType, [self::EXPORT_TYPE_CSV, self::EXPORT_TYPE_EXCEL], true))
		{
			$this->addError(new Main\Error('The export type is not supported.'));
		}
		if ($this->processToken === '')
		{
			$this->addError(new Main\Error('Process token is not specified.'));
		}

		return empty($this->getErrors());
	}

	public function dispatcherAction(): ?array
	{
		if (!$this->admitJob())
		{
			return null;
		}

		return $this->isExportCompleted ? $this->finishAction() : $this->exportAction();
	}

	public function exportAction(): ?array
	{
		if (!$this->admitJob())
		{
			return null;
		}
		if ($this->isExportCompleted)
		{
			return $this->finishAction();
		}
		$this->componentParameters = [
			'REGISTRY_JOB' => $this->registryJob,
			'REGISTRY_LANGUAGE' => $this->registryLanguage,
		];
		try
		{
			$this->stepCount++;
			parent::exportAction();
			if ($this->getErrors() !== [])
			{
				$this->terminateJob();

				return null;
			}

			return $this->isExportCompleted ? $this->finishAction() : $this->preformAnswer(self::ACTION_EXPORT);
		}
		catch (\Throwable)
		{
			$this->terminateJob();
			$this->deny('STORAGE_ERROR');

			return null;
		}
	}

	public function finishAction(): ?array
	{
		if (!$this->admitJob() || !$this->isExportCompleted || $this->processedItems !== $this->totalItems)
		{
			$this->deny();

			return null;
		}

		return $this->preformAnswer(self::ACTION_FINISH);
	}

	public function uploadAction(): null
	{
		$this->admitJob();
		$this->deny();

		return null;
	}

	public function purgeAction(): null
	{
		$this->admitJob();
		$this->deny();

		return null;
	}

	public function voidAction(): null
	{
		$this->admitJob();
		$this->deny();

		return null;
	}

	public function downloadAction(): ?Main\Engine\Response\File
	{
		if (!$this->admitJob() || !$this->isExportCompleted || $this->processedItems !== $this->totalItems)
		{
			$this->deny();

			return null;
		}
		$result = (new ExportProvider())->validateJob($this->actorId(), $this->registryJob);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());
			$this->terminateJob();

			return null;
		}

		return new Main\Engine\Response\File($this->filePath, $this->fileName, $this->getFileType());
	}

	public function cancelAction(): ?array
	{
		if (!$this->admitJob())
		{
			return null;
		}
		$result = (new ExportProvider())->cleanup($this->actorId(), $this->registryJob);
		$this->clearProgressParameters();
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return ['STATUS' => self::STATUS_COMPLETED];
	}

	public function clearAction(): ?array
	{
		return $this->cancelAction();
	}

	protected function preformAnswer($action): array
	{
		// The export summary branch never resolves a cloud download URL.
		$result = parent::preformAnswer(self::ACTION_EXPORT);
		if ($this->isExportCompleted && $this->processedItems === $this->totalItems && $this->totalItems > 0)
		{
			$result['DOWNLOAD_LINK'] = (string)$this->generateDownloadLink();
			$result['FILE_NAME'] = $this->fileName;
			$result['DOWNLOAD_LINK_NAME'] = Main\Localization\Loc::getMessage('MAIN_EXPORT_DOWNLOAD');
			$result['CLEAR_LINK_NAME'] = Main\Localization\Loc::getMessage('MAIN_EXPORT_CLEAR');
		}

		return $result;
	}

	protected function writeTempFile($data, $precedeUtf8Bom = true): void
	{
		$result = (new ExportProvider())->appendData(
			$this->actorId(), $this->registryJob, $data, $this->processedItems,
		);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());
			throw new \RuntimeException('STORAGE_ERROR');
		}
		$this->fileSize = $this->getSizeTempFile();
	}

	private function admitJob(): bool
	{
		$progress = $this->getProgressParameters();
		if ($this->isNewProcess || !$this->isComponentNameAdmitted || $this->registryJob === []
			|| ($progress[self::PROGRESS_CONTROLLER_IDENTITY_KEY] ?? null) !== self::getExportControllerIdentity()
			|| ($progress['processToken'] ?? null) !== $this->processToken
			|| $this->getStringFromRequest('COMPONENT_NAME') !== self::COMPONENT
			|| $this->getStringFromRequest('EXPORT_TYPE') !== $this->exportType)
		{
			return $this->deny();
		}
		$pass = $this->getSignedParametersFromRequest();
		if ($pass !== '' && Main\Component\ExportParameterSigner::unsign(
			self::COMPONENT, self::getExportControllerIdentity(), $pass,
		) !== $this->registryParameters)
		{
			return $this->deny();
		}
		$result = (new ExportProvider())->getAdapterState($this->actorId(), $this->registryJob);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return false;
		}
		$state = $result->getData();
		$this->filePath = $state['filePath'];
		$this->totalItems = $state['count'];
		$this->processedItems = $state['cursor'];
		$this->lastExportedId = $state['cursor'];
		$this->isExportCompleted = $state['completed'];

		return true;
	}

	private function terminateJob(): void
	{
		(new ExportProvider())->cleanup($this->actorId(), $this->registryJob);
		$this->clearProgressParameters();
	}

	private function deny(string $code = 'NOT_FOUND_OR_DENIED'): bool
	{
		$this->addErrors((new RegistryResult())->addError(new Main\Error('', $code))->getErrors());

		return false;
	}

	private function actorId(): int
	{
		return $this->userId ?? (int)$this->getCurrentUser()->getId();
	}

	private function envelope(Main\Result $result, mixed $data = null): array
	{
		return [
			'data' => $result->isSuccess() ? $data : null,
			'errors' => array_map(static fn(Main\Error $error): array => [
				'code' => $error->getCode(), 'message' => $error->getMessage(),
			], $result->getErrors()),
		];
	}
}
