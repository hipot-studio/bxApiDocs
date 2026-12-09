<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Entity\WorkflowTemplate;

use Bitrix\Main\Type\DateTime;

/**
 * A publication of the common version of a template as it was at the moment of the commit: taken under the row
 * lock of the write, so the name and the moment are those of the published version, not of a later one.
 */
final readonly class TemplatePublication
{
	/**
	 * @param DateTime $publishedAt the moment the published version was written
	 * @param bool $isFirst the first publication for everyone in the life of the template
	 * @param bool $terminationScheduled the running processes of the previous version were bound to be stopped
	 * @param int $versionNumber the number of the published version in the journal of the template; 0 - the
	 *     publication wrote no version there (a creation, a template out of the history)
	 * @param bool $registryTouched the write dropped the cache of the subscribers of the process control nodes:
	 *     the template held such a node before or after it; true when unknown, so the cache is dropped anyway.
	 *     A mark for the owner of the transaction only: it is not a part of the data of the publication
	 */
	public function __construct(
		public int $templateId,
		public string $templateName,
		public int $publishedBy,
		public DateTime $publishedAt,
		public TemplatePublicationMode $mode,
		public TemplatePublicationSource $source,
		public bool $isFirst,
		public bool $terminationScheduled = false,
		public int $versionNumber = 0,
		public bool $registryTouched = true,
	)
	{
	}

	public function withTerminationScheduled(bool $scheduled): self
	{
		return new self(
			$this->templateId,
			$this->templateName,
			$this->publishedBy,
			$this->publishedAt,
			$this->mode,
			$this->source,
			$this->isFirst,
			$scheduled,
			$this->versionNumber,
			$this->registryTouched,
		);
	}

	/**
	 * @return array{
	 *     templateId: int,
	 *     templateName: string,
	 *     publishedBy: int,
	 *     publishedAt: int,
	 *     mode: string,
	 *     source: string,
	 *     isFirst: bool,
	 *     terminationScheduled: bool,
	 *     versionNumber: int,
	 * }
	 */
	public function toArray(): array
	{
		return [
			'templateId' => $this->templateId,
			'templateName' => $this->templateName,
			'publishedBy' => $this->publishedBy,
			'publishedAt' => $this->publishedAt->getTimestamp(),
			'mode' => $this->mode->value,
			'source' => $this->source->value,
			'isFirst' => $this->isFirst,
			'terminationScheduled' => $this->terminationScheduled,
			'versionNumber' => $this->versionNumber,
		];
	}

	/**
	 * Data written before the number of the version was there is read with none (0).
	 *
	 * @return self|null null for incomplete data or data of another form
	 */
	public static function fromArray(array $data): ?self
	{
		$templateId = $data['templateId'] ?? null;
		$templateName = $data['templateName'] ?? null;
		$publishedBy = $data['publishedBy'] ?? null;
		$publishedAt = $data['publishedAt'] ?? null;
		$mode = is_string($data['mode'] ?? null) ? TemplatePublicationMode::tryFrom($data['mode']) : null;
		$source = is_string($data['source'] ?? null) ? TemplatePublicationSource::tryFrom($data['source']) : null;
		$isFirst = $data['isFirst'] ?? null;
		$terminationScheduled = $data['terminationScheduled'] ?? null;
		$versionNumber = $data['versionNumber'] ?? 0;

		if (
			!is_int($templateId)
			|| !is_string($templateName)
			|| !is_int($publishedBy)
			|| !is_int($publishedAt)
			|| $mode === null
			|| $source === null
			|| !is_bool($isFirst)
			|| !is_bool($terminationScheduled)
			|| !is_int($versionNumber)
			|| $versionNumber < 0
		)
		{
			return null;
		}

		return new self(
			$templateId,
			$templateName,
			$publishedBy,
			DateTime::createFromTimestamp($publishedAt),
			$mode,
			$source,
			$isFirst,
			$terminationScheduled,
			$versionNumber,
		);
	}
}
