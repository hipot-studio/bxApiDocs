<?php

namespace Bitrix\Bizproc\Api\Response\WorkflowTemplateHistoryService;

use Bitrix\Bizproc\Internal\Service\Analytics\TemplatePublicationFacts;
use Bitrix\Bizproc\Result;

final class RecordPublicationResponse extends Result
{
	private ?TemplatePublicationFacts $publicationFacts = null;

	public function getVersionNumber(): int
	{
		return $this->data['versionNumber'] ?? 0;
	}

	public function setVersionNumber(int $versionNumber): self
	{
		$this->data['versionNumber'] = $versionNumber;

		return $this;
	}

	/**
	 * What the write of the common version published, for the owner of its transaction to report once the
	 * transaction is committed.
	 *
	 * @internal the facts belong to the module; another module hands the whole response to
	 * {@see \Bitrix\Bizproc\Public\Service\Analytics\AnalyticsReporter::templatePublicationRecorded()}
	 */
	public function getPublicationFacts(): ?TemplatePublicationFacts
	{
		return $this->publicationFacts;
	}

	/**
	 * @internal the facts are put by the writer of the module only
	 */
	public function setPublicationFacts(?TemplatePublicationFacts $publicationFacts): self
	{
		$this->publicationFacts = $publicationFacts;

		return $this;
	}
}
