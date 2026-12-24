<?php

namespace Bitrix\Bizproc\Api\Response\WorkflowTemplateService;

use Bitrix\Bizproc\Api\Enum\Template\TemplateActivationBlock;
use Bitrix\Bizproc\Internal\Service\Analytics\TemplatePublicationFacts;
use Bitrix\Bizproc\Public\Entity\WorkflowTemplate\TemplatePublication;
use Bitrix\Bizproc\Result;

final class SaveTemplateResponse extends Result
{
	// Kept beside the data: the editors hand the data of the response over to the client as it is.
	private ?TemplatePublicationFacts $publicationFacts = null;
	private ?TemplatePublication $publication = null;
	private ?bool $active = null;
	private ?TemplateActivationBlock $activationBlock = null;

	public function getTemplateId(): int
	{
		return $this->data['templateId'] ?? 0;
	}

	public function setTemplateId(int $templateId): self
	{
		$this->data['templateId'] = $templateId;

		return $this;
	}

	public function getActivityErrors(): array
	{
		return $this->data['activityErrors'] ?? [];
	}

	public function setActivityErrors(array $errors): self
	{
		$this->data['activityErrors'] = $errors;

		return $this;
	}

	/**
	 * What the write published, for the owner of its transaction to report once the transaction is committed.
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

	/**
	 * The publication the write made with the intent of its caller, for the owner of its transaction to tell about
	 * once the transaction is committed; null when the write is no such publication or was refused.
	 */
	public function getPublication(): ?TemplatePublication
	{
		return $this->publication;
	}

	public function setPublication(?TemplatePublication $publication): self
	{
		$this->publication = $publication;

		return $this;
	}

	/**
	 * Whether the template is put to work after the write; null when the request did not ask to activate it.
	 */
	public function isActive(): ?bool
	{
		return $this->active;
	}

	/**
	 * Why the requested activation was left undone: the activity of the copy belongs to its own flow.
	 */
	public function getActivationBlock(): ?TemplateActivationBlock
	{
		return $this->activationBlock;
	}

	/**
	 * @internal the activation is put by the writer of the module only
	 */
	public function setActivation(?bool $isActive, ?TemplateActivationBlock $block = null): self
	{
		$this->active = $isActive;
		$this->activationBlock = $block;

		return $this;
	}
}
