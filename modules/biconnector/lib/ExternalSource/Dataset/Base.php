<?php

namespace Bitrix\BIConnector\ExternalSource\Dataset;

use Bitrix\Main;
use Bitrix\BIConnector;

abstract class Base extends BIConnector\DataSource\BIBuilderDataset
{
	protected ?BIConnector\ExternalSource\Internal\ExternalDataset $dataset = null;

	/** @var BIConnector\ExternalSource\Internal\ExternalDatasetField[]|null Fields read for many datasets at once. */
	private ?array $loadedFields = null;

	private bool $publishFieldDescriptions = false;

	/**
	 * @return Main\Result
	 */
	protected function onBeforeEvent(): Main\Result
	{
		$result = parent::onBeforeEvent();

		if (!BIConnector\Configuration\Feature::isExternalEntitiesEnabled())
		{
			$result->addError(new Main\Error('Feature is not enabled for this dataset'));
		}

		return $result;
	}

	public static function createDataset(
		BIConnector\ExternalSource\Internal\ExternalDataset $dataset,
		Main\DB\Connection $dataConnection,
		?string $languageId = null,
	): self
	{
		return (new static($dataConnection, $languageId))->setDataset($dataset);
	}

	protected function getDataset(): BIConnector\ExternalSource\Internal\ExternalDataset
	{
		if ($this->dataset === null)
		{
			throw new \Bitrix\Main\SystemException('Dataset is not initialized. Use createDataset() factory method.');
		}

		return $this->dataset;
	}

	protected function setDataset(BIConnector\ExternalSource\Internal\ExternalDataset $dataset): self
	{
		$this->dataset = $dataset;

		return $this;
	}

	/**
	 * @inheritDoc
	 */
	abstract protected function getResultTableName(): string;

	/**
	 * @inheritDoc
	 */
	abstract public function getSqlTableAlias(): string;

	/**
	 * @inheritDoc
	 */
	abstract protected function getConnectionTableName(): string;

	protected function getFields(): array
	{
		$result = [];
		$this->publishFieldDescriptions = Main\Config\Feature::isEnabled(
			BIConnector\Public\Features\AgentDataConnect::class,
		);

		$fields = $this->loadedFields
			?? BIConnector\ExternalSource\DatasetManager::getDatasetFieldsById($this->getDataset()->getId())
		;
		foreach ($fields as $field)
		{
			if (!$field->getVisible())
			{
				continue;
			}

			$result[] = $this->getField($field);
		}

		return $result;
	}

	protected function getField(BIConnector\ExternalSource\Internal\ExternalDatasetField $datasetField): BIConnector\DataSource\DatasetField
	{
		$type = $datasetField->getEnumType();
		$name = $datasetField->getName();

		$filed = match ($type) {
			BIConnector\ExternalSource\FieldType::Int => new BIConnector\DataSource\Field\IntegerField($name),
			BIConnector\ExternalSource\FieldType::String => new BIConnector\DataSource\Field\StringField($name),
			BIConnector\ExternalSource\FieldType::Double, BIConnector\ExternalSource\FieldType::Money => new BIConnector\DataSource\Field\DoubleField($name),
			BIConnector\ExternalSource\FieldType::Date => new BIConnector\DataSource\Field\DateField($name),
			BIConnector\ExternalSource\FieldType::DateTime => new BIConnector\DataSource\Field\DateTimeField($name),
			default => new BIConnector\DataSource\Field\StringField($name),
		};

		$filed->setDescription($this->getFieldDescription($datasetField));
		$filed->setDescriptionFull($datasetField->getName());

		return $filed;
	}

	protected function getFieldDescription(
		BIConnector\ExternalSource\Internal\ExternalDatasetField $datasetField,
	): string
	{
		$description = $datasetField->getDescription();
		if ($this->publishFieldDescriptions && $description !== null && trim($description) !== '')
		{
			return $description;
		}

		return $datasetField->getName();
	}

	protected function getTableDescription(): string
	{
		return $this->getDataset()->getDescription() ?: $this->getDataset()->getName();
	}

	protected function getVerboseName(): ?string
	{
		$verboseName = trim((string)$this->getDataset()->getVerboseName());

		return $verboseName !== '' ? $verboseName : null;
	}

	protected function getTableDescriptionFull(): string
	{
		return (string)$this->getDataset()->getDescription();
	}

	protected function getConnector(string $name, BIConnector\DataSourceConnector\FieldCollection $fields, array $datasetInfo): BIConnector\DataSourceConnector\Connector\Base
	{
		return Connector\Factory::getConnector($this->getDataset()->getEnumType(), $name, $fields, $datasetInfo);
	}

	public static function onBIBuilderExternalDataSources(Main\Event $event)
	{
		$params = $event->getParameters();
		$manager = $params[0];
		$languageId = $params[2];
		$connection = $manager->getDatabaseConnection();
		if (!$connection)
		{
			return;
		}

		$result = &$params[1];
		$eventTableName = $params[3];

		$connectors = static::buildConnectors(
			$connection,
			$languageId,
			!empty($eventTableName) ? [$eventTableName] : null,
		);
		foreach ($connectors as $tableName => $connector)
		{
			$result[$tableName] = $connector;
		}
	}

	/**
	 * The connectors of the external datasets, as the handler of OnBIBuilderDataSources gives them.
	 *
	 * @param Main\DB\Connection $connection
	 * @param string|null $languageId
	 * @param string[]|null $tableNames Only these tables; null - every external dataset.
	 *
	 * @return array<string, BIConnector\DataSourceConnector\Connector\Base> By the name of the table.
	 */
	public static function buildConnectors(
		Main\DB\Connection $connection,
		?string $languageId,
		?array $tableNames = null,
	): array
	{
		if ($tableNames === [])
		{
			return [];
		}

		$filter = $tableNames !== null ? ['@NAME' => array_values(array_unique($tableNames))] : [];
		$tableNames = $tableNames !== null ? array_flip($tableNames) : null;

		// The datasets that are published are picked first: the fields are read only for them.
		$datasets = [];
		foreach (BIConnector\ExternalSource\DatasetManager::getList($filter) as $externalDataset)
		{
			try
			{
				$dataset = Factory::getDataset($externalDataset, $connection, $languageId);
				if ($tableNames !== null && !isset($tableNames[$dataset->getResultTableName()]))
				{
					continue;
				}

				if (!$dataset->onBeforeEvent()->isSuccess())
				{
					continue;
				}

				$datasets[$externalDataset->getId()] = $dataset;
			}
			catch (\Exception $e)
			{
				continue;
			}
		}

		try
		{
			$fieldsByDataset = self::loadFieldsByDataset(array_keys($datasets));
		}
		catch (\Exception $e)
		{
			// each dataset reads its own fields then, and an error of one leaves the others in the catalog
			$fieldsByDataset = null;
		}

		$result = [];
		foreach ($datasets as $datasetId => $dataset)
		{
			try
			{
				if ($fieldsByDataset !== null)
				{
					$dataset->loadedFields = $fieldsByDataset[$datasetId] ?? [];
				}

				$fields = new BIConnector\DataSourceConnector\FieldCollection();
				foreach ($dataset->getDatasetFields() as $field)
				{
					$fields->add($dataset->prepareFieldDto($field));
				}

				$tableName = $dataset->getResultTableName();
				$result[$tableName] = $dataset->getConnector($tableName, $fields, $dataset->getResult());
			}
			catch (\Exception $e)
			{
				continue;
			}
		}

		return $result;
	}

	/**
	 * The fields of the datasets in one query, each dataset otherwise reads its own fields per representation.
	 *
	 * @param int[] $datasetIds
	 * @return array<int, BIConnector\ExternalSource\Internal\ExternalDatasetField[]>
	 */
	private static function loadFieldsByDataset(array $datasetIds): array
	{
		if ($datasetIds === [])
		{
			return [];
		}

		$fields = BIConnector\ExternalSource\Internal\ExternalDatasetFieldTable::getList([
			'select' => ['*'],
			'filter' => ['@DATASET_ID' => $datasetIds],
			'order' => ['ID' => 'ASC'],
		])->fetchCollection();

		$result = [];
		foreach ($fields as $field)
		{
			$result[$field->getDatasetId()][] = $field;
		}

		return $result;
	}
}
