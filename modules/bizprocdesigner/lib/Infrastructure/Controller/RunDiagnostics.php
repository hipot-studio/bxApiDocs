<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Infrastructure\Controller;

use Bitrix\Bizproc\Api\Enum\ErrorMessage;
use Bitrix\Bizproc\Public\Provider\RunDiagnostics\Dto\RunDiagnostics as RunDiagnosticsDto;
use Bitrix\Bizproc\Public\Provider\RunDiagnostics\Dto\RunItem;
use Bitrix\Bizproc\Public\Provider\RunDiagnostics\RunDiagnosticsProvider;
use Bitrix\BizprocDesigner\Internal\Config\Feature;
use Bitrix\BizprocDesigner\Internal\Service\TemplateEditAccess;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Engine\JsonController;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;

/**
 * Diagnostics of production runs on the scheme of the editor. The editor is entered here, the diagnostics itself
 * lives in {@see RunDiagnosticsProvider}, which also asks for the right to publish before the journal of a template
 * is switched on.
 */
class RunDiagnostics extends JsonController
{
	private ?RunDiagnosticsProvider $provider = null;
	private ?TemplateEditAccess $editAccess = null;

	protected function init(): void
	{
		parent::init();

		Loader::requireModule('bizproc');
	}

	public function configureActions(): array
	{
		$postOnly = [
			'+prefilters' => [new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST])],
		];

		return [
			'list' => $postOnly,
			'get' => $postOnly,
			'enableTemplateJournal' => $postOnly,
		];
	}

	public function listAction(int $templateId, ?string $cursor = null): ?array
	{
		if ($this->refuseForbidden($templateId))
		{
			return null;
		}

		$result = $this->provider()->listRuns($templateId, $this->getUserId(), $cursor);
		if (!$this->isSuccessful($result))
		{
			return null;
		}

		$data = $result->getData();

		return [
			'items' => array_map(static fn(RunItem $item): array => $item->toArray(), $data['items']),
			'nextCursor' => $data['nextCursor'],
			'journal' => $data['journal'],
		];
	}

	public function getAction(int $templateId, string $workflowId): ?array
	{
		if ($this->refuseForbidden($templateId))
		{
			return null;
		}

		$result = $this->provider()->getRun($templateId, $workflowId, $this->getUserId());
		if (!$this->isSuccessful($result))
		{
			return null;
		}

		/** @var RunDiagnosticsDto $run */
		$run = $result->getData()['run'];

		return $run->toArray();
	}

	public function enableTemplateJournalAction(int $templateId): ?array
	{
		if ($this->refuseForbidden($templateId))
		{
			return null;
		}

		$result = $this->provider()->enableTemplateJournal($templateId, $this->getUserId());
		if (!$this->isSuccessful($result))
		{
			return null;
		}

		return $result->getData();
	}

	/**
	 * A disabled feature, a system or missing template and a missing right answer the same way, so neither the
	 * rollout of the feature nor the existence of the template can be read from the answer.
	 */
	private function refuseForbidden(int $templateId): bool
	{
		if (Feature::instance()->isRunDiagnosticsAvailable())
		{
			$tpl = $this->editAccess()->resolve($templateId);
			if ($tpl !== null && $this->editAccess()->canEdit($tpl, $this->getUserId()))
			{
				return false;
			}
		}

		$this->addError(ErrorMessage::ACCESS_DENIED->getCodedError());

		return true;
	}

	private function isSuccessful(Result $result): bool
	{
		if ($result->isSuccess())
		{
			return true;
		}

		$this->addErrors($result->getErrors());

		return false;
	}

	private function provider(): RunDiagnosticsProvider
	{
		return $this->provider ??= new RunDiagnosticsProvider();
	}

	private function editAccess(): TemplateEditAccess
	{
		return $this->editAccess ??= new TemplateEditAccess();
	}

	private function getUserId(): int
	{
		return (int)CurrentUser::get()->getId();
	}
}
