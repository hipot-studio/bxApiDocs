<?php

namespace Bitrix\Tasks\Rest\Controllers;

use Bitrix\Main\Error;
use Bitrix\Main\Controller;
use CTempFile;

class Export extends Controller\Export
{
	protected $module = 'tasks';

	protected ?string $entityType = null;

	/**
	 * Initializes controller.
	 */
	protected function init(): void
	{
		$this->keepFieldInProcess('entityType');

		$entityType = $this->request->get('ENTITY_TYPE');
		$this->entityType = is_string($entityType) ? $entityType : null;

		parent::init();
	}

	/**
	 * Checks for common errors.
	 *
	 * @param \Bitrix\Main\Engine\Action $action Action.
	 */
	protected function checkCommonErrors($action): bool
	{
		parent::checkCommonErrors($action);

		// the value becomes a path segment of the temporary directory, and neither
		// CTempFile::GetDirectoryName() nor CheckDirPath() strips ".." from it
		if ($this->entityType !== null && !preg_match('/^[A-Za-z0-9_]*$/D', $this->entityType))
		{
			$this->addError(new Error('Undefined entity type is specified.'));
		}

		return empty($this->getErrors());
	}

	/**
	 * Returns file name
	 */
	protected function generateExportFileName(): string
	{
		return 'tasks_' . bin2hex(random_bytes(16)) . '.xls';
	}

	/**
	 * Returns temporally directory
	 */
	protected function generateTempDirPath(): string
	{
		$tempDir = CTempFile::GetDirectoryName(
			self::KEEP_FILE_HOURS,
			[
				$this->module,
				uniqid((string)$this->entityType. '_export_', true)
			]
		);

		CheckDirPath($tempDir);

		return $tempDir;
	}

	/**
	 * Generate link to download local exported temporally file.
	 */
	protected function generateDownloadLink(): string
	{
		$params = [
			'PROCESS_TOKEN' => $this->processToken,
			'EXPORT_TYPE' => $this->exportType,
			'COMPONENT_NAME' => $this->componentName,
			'ENTITY_TYPE' => $this->entityType,
		];

		return $this->getActionUri(self::ACTION_DOWNLOAD, $params);
	}
}
