<?php

declare(strict_types=1);

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Access\Measure\MeasureAccess;
use Bitrix\Crm\V2\Public\Command\Measure\SaveMeasureCommand;
use Bitrix\Crm\V2\Public\Provider\Measure\MeasureFormProvider;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\Contract\Controllerable;
use Bitrix\Main\Error;
use Bitrix\Main\Errorable;
use Bitrix\Main\ErrorableImplementation;
use Bitrix\Main\ErrorCollection;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

Loc::loadMessages(__FILE__);

class CrmConfigMeasureFormComponent extends CBitrixComponent implements Controllerable, Errorable
{
	use ErrorableImplementation;

	private const FIELDS = [
		'CODE',
		'MEASURE_TITLE',
		'SYMBOL_RUS',
		'SYMBOL_INTL',
		'SYMBOL_LETTER_INTL',
		'IS_DEFAULT',
	];

	public function __construct($component = null)
	{
		parent::__construct($component);
		$this->errorCollection = new ErrorCollection();
	}

	public function configureActions(): array
	{
		return [
			'save' => [
				'prefilters' => [
					new ActionFilter\Authentication(),
					new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
					new ActionFilter\Csrf(),
				],
			],
		];
	}

	public function executeComponent(): void
	{
		$listUrl = Loader::includeModule('crm')
			? Container::getInstance()->getRouter()->getMeasureGridUrl()->getUri()
			: ''
		;
		$bootstrap = [
			'mode' => null,
			'measureId' => null,
			'fields' => null,
			'listUrl' => $listUrl,
			'loadError' => null,
		];

		$rawId = $this->arParams['measureId'] ?? null;
		if (!is_string($rawId) || !$this->isValidId($rawId))
		{
			$bootstrap['loadError'] = $this->loadError('INVALID_ID');
		}
		elseif (!Loader::includeModule('catalog'))
		{
			$bootstrap['loadError'] = $this->loadError('LOAD_FAILED');
		}
		elseif ($rawId === '0')
		{
			try
			{
				if (!(new MeasureAccess())->canEdit())
				{
					$bootstrap['loadError'] = $this->loadError('ACCESS_DENIED');
				}
				else
				{
					$bootstrap['mode'] = 'create';
					$bootstrap['measureId'] = '0';
					$bootstrap['fields'] = [
						'CODE' => '',
						'MEASURE_TITLE' => '',
						'SYMBOL_RUS' => '',
						'SYMBOL_INTL' => '',
						'SYMBOL_LETTER_INTL' => '',
						'IS_DEFAULT' => 'N',
					];
				}
			}
			catch (Throwable)
			{
				$bootstrap['loadError'] = $this->loadError('LOAD_FAILED');
			}
		}
		else
		{
			$result = (new MeasureFormProvider())->get((int)$rawId);
			if (!$result->isSuccess())
			{
				$error = $result->getErrors()[0];
				$bootstrap['loadError'] = [
					'code' => (string)$error->getCode(),
					'message' => $error->getMessage(),
				];
			}
			else
			{
				$bootstrap['mode'] = 'edit';
				$bootstrap['measureId'] = $rawId;
				$bootstrap['fields'] = $this->mapFields($result->getData()['fields']);
			}
		}

		$this->arResult['BOOTSTRAP'] = $bootstrap;
		$this->includeComponentTemplate();
	}

	public function saveAction($measureId = null, $fields = null): ?array
	{
		if (!Loader::includeModule('crm') || !Loader::includeModule('catalog'))
		{
			return $this->saveError('SAVE_FAILED');
		}

		$payload = is_array($measureId) && $fields === null
			? $measureId
			: ['measureId' => $measureId, 'fields' => $fields]
		;
		if (!array_key_exists('measureId', $payload) || $payload['measureId'] === null)
		{
			return $this->saveError('INVALID_ID');
		}
		if (!is_string($payload['measureId']))
		{
			return $this->saveError('INVALID_PAYLOAD');
		}

		if (
			array_diff(array_keys($payload), ['measureId', 'fields']) !== []
			|| $this->hasUnexpectedPostKeys()
			|| !is_array($payload['fields'] ?? null)
		)
		{
			return $this->saveError('INVALID_PAYLOAD');
		}

		$result = (new SaveMeasureCommand())->execute($payload['measureId'], $payload['fields']);
		if (!$result->isSuccess())
		{
			$this->errorCollection->add($result->getErrors());

			return null;
		}

		return ['status' => 'success', 'id' => $result->getData()['id']];
	}

	private function hasUnexpectedPostKeys(): bool
	{
		$allowed = [
			'measureId', 'fields', 'sessid', 'c', 'action', 'mode', 'signedParameters', 'scope', 'SITE_ID',
		];

		return array_diff(array_keys($_POST), $allowed) !== [];
	}

	private function isValidId(string $id): bool
	{
		if ($id === '0')
		{
			return true;
		}
		if (preg_match('/^[1-9][0-9]*$/D', $id) !== 1)
		{
			return false;
		}
		$max = (string)PHP_INT_MAX;

		return strlen($id) < strlen($max)
			|| (strlen($id) === strlen($max) && strcmp($id, $max) <= 0)
		;
	}

	private function mapFields(array $row): array
	{
		return [
			'CODE' => (string)$row['CODE'],
			'MEASURE_TITLE' => (string)($row['MEASURE_TITLE'] ?? ''),
			'SYMBOL_RUS' => (string)($row['SYMBOL_RUS'] ?? ''),
			'SYMBOL_INTL' => (string)($row['SYMBOL_INTL'] ?? ''),
			'SYMBOL_LETTER_INTL' => (string)($row['SYMBOL_LETTER_INTL'] ?? ''),
			'IS_DEFAULT' => $row['IS_DEFAULT'] === true || $row['IS_DEFAULT'] === 'Y' ? 'Y' : 'N',
		];
	}

	private function loadError(string $code): array
	{
		return [
			'code' => $code,
			'message' => Loc::getMessage('CRM_MEASURE_FORM_' . $code) ?: 'Unable to load measure',
		];
	}

	private function saveError(string $code): ?array
	{
		$this->errorCollection->setError(new Error(
			Loc::getMessage('CRM_MEASURE_FORM_' . $code) ?: 'Unable to save measure',
			$code,
		));

		return null;
	}
}
