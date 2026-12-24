<?php

namespace Bitrix\BIConnector\ExternalSource\Viewer;

use Bitrix\BIConnector;

final class ViewerBuilder
{
	private BIConnector\ExternalSource\Type $type;
	private ?array $file = null;
	private ?int $sourceId = null;
	private ?array $externalTableData = null;
	private ?array $settings = null;
	private bool $restDiagnosticsMode = false;

	public function __construct(private readonly ?\Closure $sourceFactory = null)
	{
	}

	public function setType(BIConnector\ExternalSource\Type $type): self
	{
		$this->type = $type;

		return $this;
	}

	public function setFile(array $file): self
	{
		$this->file = $file;

		return $this;
	}

	public function setSourceId(int $sourceId): self
	{
		$this->sourceId = $sourceId;

		return $this;
	}

	public function setExternalTableData(array $externalTableData): self
	{
		$this->externalTableData = $externalTableData;

		return $this;
	}

	public function setSettings(array $settings): self
	{
		$this->settings = $settings;

		return $this;
	}

	/**
	 * Lets a REST source name the reason of its failure; other sources ignore it.
	 */
	public function setRestDiagnosticsMode(bool $isEnabled): self
	{
		$this->restDiagnosticsMode = $isEnabled;

		return $this;
	}

	public function build(): Viewer
	{
		$provider = $this->getProvider();

		return new Viewer($provider);
	}

	private function getProvider(): Provider\Provider
	{
		$provider = new Provider\NullProvider();

		if ($this->type === BIConnector\ExternalSource\Type::Csv && $this->file)
		{
			$provider = new Provider\Csv();
			$provider->setFile($this->file);

			return $provider;
		}

		if ($this->type === BIConnector\ExternalSource\Type::Source1C)
		{
			$provider = new Provider\Source1C($this->sourceFactory);
			$settings = $this->settings;
			$settings['dataset'] = $this->externalTableData;
			$provider
				->setSourceId($this->sourceId ?? 0)
				->setSettings($settings)
			;
		}

		if ($this->type === BIConnector\ExternalSource\Type::Rest)
		{
			$provider = new Provider\Rest();
			$settings = $this->settings;
			$settings['dataset'] = $this->externalTableData;
			$provider
				->setSourceId($this->sourceId ?? 0)
				->setSettings($settings)
				->setDiagnosticsMode($this->restDiagnosticsMode)
			;
		}
		if (
			$this->type === BIConnector\ExternalSource\Type::Mysql
			|| $this->type === BIConnector\ExternalSource\Type::Pgsql
			|| $this->type === BIConnector\ExternalSource\Type::Clickhouse
		)
		{
			$provider = new Provider\ExternalSql($this->type, $this->sourceFactory);
			$settings = $this->settings;
			$settings['dataset'] = $this->externalTableData;
			$provider
				->setSourceId($this->sourceId ?? 0)
				->setSettings($settings)
			;
		}

		return $provider;
	}
}
