<?php

namespace Bitrix\MessageService\Providers\Base;

use Bitrix\Main;
use Bitrix\Main\Security\Cipher;
use Bitrix\MessageService\Providers\Encryptor;
use Bitrix\MessageService\Providers\OptionManager;

class Option implements OptionManager
{
	use Encryptor;

	protected ?array $options;

	protected string $providerType;
	protected string $providerId;
	protected string $dbOptionName;

	protected int $socketTimeout = 10;
	protected int $streamTimeout = 30;

	public function __construct(string $providerType, string $providerId)
	{
		$this->options = null;

		$this->providerType = mb_strtolower($providerType);
		$this->providerId = $providerId;

		$this->dbOptionName = 'sender.' . $this->providerType . '.' . $this->providerId;
	}

	/**
	 * @return int
	 */
	public function getSocketTimeout(): int
	{
		return $this->socketTimeout;
	}

	/**
	 * @param int $socketTimeout
	 * @return Option
	 */
	public function setSocketTimeout(int $socketTimeout): OptionManager
	{
		$this->socketTimeout = $socketTimeout;
		return $this;
	}

	/**
	 * @return int
	 */
	public function getStreamTimeout(): int
	{
		return $this->streamTimeout;
	}

	/**
	 * @param int $streamTimeout
	 * @return Option
	 */
	public function setStreamTimeout(int $streamTimeout): OptionManager
	{
		$this->streamTimeout = $streamTimeout;
		return $this;
	}

	public function setOptions(array $options): OptionManager
	{
		$this->options = $options;

		Main\Config\Option::set(
			'messageservice',
			$this->dbOptionName,
			$this->serializeOptions($options)
		);

		return $this;
	}

	/**
	 * Creates the option row only when it is missing and returns the value that won in the database.
	 *
	 * The insert bypasses the managed option cache, so the winning value is read back under a row
	 * lock and written through the public setter to drop that cache. The write stays inside the
	 * transaction: after the lock is released a parallel writer may store a newer set.
	 */
	public function insertIfAbsent(array $options): array
	{
		$connection = Main\Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();

		$moduleId = $sqlHelper->forSql('messageservice');
		$optionName = $sqlHelper->forSql($this->dbOptionName);
		$value = $sqlHelper->forSql($this->serializeOptions($options));

		$selectSql = "SELECT VALUE FROM b_option WHERE MODULE_ID = '{$moduleId}' AND NAME = '{$optionName}'";

		$connection->startTransaction();
		try
		{
			$connection->queryExecute(
				$sqlHelper->getInsertIgnore(
					'b_option',
					'(MODULE_ID, NAME, VALUE)',
					"VALUES ('{$moduleId}', '{$optionName}', '{$value}')"
				)
			);

			$row = $connection->query($selectSql . ' FOR UPDATE')->fetch();
			$storedValue = is_array($row) ? (string)$row['VALUE'] : '';
			Main\Config\Option::set('messageservice', $this->dbOptionName, $storedValue);

			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}

		$this->options = $this->unserializeOptions($storedValue);

		return $this->options;
	}

	/**
	 * Re-reads the option row under a lock and replaces the in-memory set with it.
	 */
	public function lockAndReload(): array
	{
		$connection = Main\Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();

		$moduleId = $sqlHelper->forSql('messageservice');
		$optionName = $sqlHelper->forSql($this->dbOptionName);

		$row = $connection->query(
			"SELECT VALUE FROM b_option WHERE MODULE_ID = '{$moduleId}' AND NAME = '{$optionName}' FOR UPDATE"
		)->fetch();

		$this->options = $this->unserializeOptions(is_array($row) ? (string)$row['VALUE'] : '');

		return $this->options;
	}

	public function setOption(string $optionName, $optionValue): OptionManager
	{
		$options = $this->getOptions();

		if (!isset($options[$optionName]) || $options[$optionName] !== $optionValue)
		{
			$options[$optionName] = $optionValue;
			$this->setOptions($options);
		}

		return $this;
	}

	public function getOptions(): array
	{
		$this->options ??= $this->loadOptions();

		return $this->options;
	}

	public function getOption(string $optionName, $defaultValue = null)
	{
		$this->getOptions();

		return $this->options[$optionName] ?? $defaultValue;
	}

	public function clearOptions(): OptionManager
	{
		$this->options = [];
		Main\Config\Option::delete('messageservice', array('name' => $this->dbOptionName));

		return $this;
	}

	protected function loadOptions(): array
	{
		return $this->unserializeOptions(Main\Config\Option::get('messageservice', $this->dbOptionName));
	}

	protected function serializeOptions(array $options): string
	{
		$encryptedData = [
			'crypto' => 'Y',
			'data' => self::encrypt(serialize($options), $this->providerType . '-' . $this->providerId)
		];

		return serialize($encryptedData);
	}

	protected function unserializeOptions(string $storedValue): array
	{
		if ($storedValue === '')
		{
			return [];
		}

		$data = unserialize($storedValue, ['allowed_classes' => false]);

		if (!is_array($data) || (!isset($data['crypto']) && !isset($data['data'])))
		{
			return is_array($data) ? $data : [];
		}

		$decryptedData = self::decrypt((string)$data['data'], $this->providerType . '-' . $this->providerId);
		$options = unserialize($decryptedData, ['allowed_classes' => false]);

		return is_array($options) ? $options : [];
	}

	public function getProviderId(): string
	{
		return $this->providerId;
	}
}