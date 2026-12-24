<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Infrastructure\Controller;

use Bitrix\Bizproc\Api\Enum\ErrorMessage;
use Bitrix\Bizproc\Public\Provider\RunDiagnostics\Dto\RunDiagnostics as RunDiagnosticsDto;
use Bitrix\Bizproc\Public\Provider\RunDiagnostics\RunDiagnosticsProvider;
use Bitrix\BizprocDesigner\Internal\Config\Feature;
use Bitrix\BizprocDesigner\Internal\Service\TemplateEditAccess;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Engine\JsonController;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;

/**
 * The states of the nodes of the run of a debug session on the scheme of the editor. The editor is entered here, the
 * diagnostics itself and the right to read the session live in {@see RunDiagnosticsProvider}.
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
		return [
			'getSession' => [
				'+prefilters' => [new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST])],
			],
		];
	}

	public function getSessionAction(int $templateId, int $debugSessionId): ?array
	{
		if ($this->refuseForbidden($templateId))
		{
			return null;
		}

		$result = $this->provider()->getSessionNodes($templateId, $debugSessionId, $this->getUserId());
		if (!$this->isSuccessful($result))
		{
			return null;
		}

		/** @var RunDiagnosticsDto $run */
		$run = $result->getData()['run'];

		return $run->toArray();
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
