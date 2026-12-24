<?php

namespace Bitrix\Mail\Controller;

use Bitrix\Mail\Helper\Label\LabelsFeature;
use Bitrix\Mail\Internal\Service\Label\LabelRuleService;
use Bitrix\Mail\Internal\Service\Label\RuleConditionRegistry;
use Bitrix\Main\Engine\Action;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;

Loc::loadMessages(__FILE__);

class LabelRule extends Controller
{
	private const ERROR_MESSAGE_KEYS = [
		LabelRuleService::ERROR_ACCESS_DENIED => 'MAIL_LABEL_RULE_ERROR_ACCESS_DENIED',
		LabelRuleService::ERROR_RULE_NOT_FOUND => 'MAIL_LABEL_RULE_ERROR_NOT_FOUND',
		LabelRuleService::ERROR_RULE_EMPTY => 'MAIL_LABEL_RULE_ERROR_EMPTY',
		LabelRuleService::ERROR_RULE_LIMIT_EXCEEDED => 'MAIL_LABEL_RULE_ERROR_LIMIT_EXCEEDED',
		LabelRuleService::ERROR_CONDITION_UNKNOWN => 'MAIL_LABEL_RULE_ERROR_CONDITION_UNKNOWN',
		LabelRuleService::ERROR_CONDITION_INVALID => 'MAIL_LABEL_RULE_ERROR_CONDITION_INVALID',
		LabelRuleService::ERROR_CONDITION_LIMIT_EXCEEDED => 'MAIL_LABEL_RULE_ERROR_CONDITION_LIMIT_EXCEEDED',
	];

	private ?LabelRuleService $ruleService = null;
	private ?RuleConditionRegistry $conditionRegistry = null;

	protected function getDefaultPreFilters(): array
	{
		$filters = parent::getDefaultPreFilters();
		if (Loader::includeModule('intranet'))
		{
			$filters[] = new \Bitrix\Intranet\ActionFilter\IntranetUser();
		}

		return $filters;
	}

	public function configureActions()
	{
		return [
			'list' => [
				'+prefilters' => [
					new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_GET, ActionFilter\HttpMethod::METHOD_POST]),
				],
			],
			'conditionTypes' => [
				'+prefilters' => [
					new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_GET, ActionFilter\HttpMethod::METHOD_POST]),
				],
			],
			'save' => [
				'+prefilters' => [
					new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
					new ActionFilter\Csrf(),
				],
			],
			'delete' => [
				'+prefilters' => [
					new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
					new ActionFilter\Csrf(),
				],
			],
		];
	}

	/**
	 * Rules do not exist without labels, so the domain lives behind the same flag.
	 */
	protected function processBeforeAction(Action $action)
	{
		if (!LabelsFeature::isEnabled())
		{
			$this->addError($this->localizeError(LabelRuleService::ERROR_ACCESS_DENIED));

			return false;
		}

		return parent::processBeforeAction($action);
	}

	public function listAction(int $labelId): ?array
	{
		return $this->respond($this->getRuleService()->listRules($this->getCurrentUserId(), $labelId));
	}

	/**
	 * Without $id a rule is created, with $id it is rewritten whole together with its conditions.
	 *
	 * @param mixed $conditions Validated here for a domain error response.
	 */
	public function saveAction(int $labelId, $conditions, int $id = 0): ?array
	{
		if (!is_array($conditions))
		{
			$this->addError($this->localizeError(LabelRuleService::ERROR_CONDITION_INVALID));

			return null;
		}

		return $this->respond(
			$this->getRuleService()->saveRule($this->getCurrentUserId(), $labelId, $conditions, $id > 0 ? $id : null),
		);
	}

	public function deleteAction(int $id): ?array
	{
		return $this->respond($this->getRuleService()->deleteRule($this->getCurrentUserId(), $id));
	}

	/**
	 * The condition constructor of the client is built from this answer alone.
	 */
	public function conditionTypesAction(): array
	{
		return [
			'types' => $this->getConditionRegistry()->getTypeDescriptions(),
			'maxRules' => max(0, $this->getRuleService()->getRulesLimit()),
		];
	}

	protected function getRuleService(): LabelRuleService
	{
		return $this->ruleService ??= new LabelRuleService();
	}

	protected function getConditionRegistry(): RuleConditionRegistry
	{
		return $this->conditionRegistry ??= new RuleConditionRegistry();
	}

	private function respond(Result $result): ?array
	{
		if (!$result->isSuccess())
		{
			foreach ($result->getErrors() as $error)
			{
				$this->addError($this->localizeError((string)$error->getCode()));
			}

			return null;
		}

		return $result->getData();
	}

	private function localizeError(string $code): Error
	{
		$key = self::ERROR_MESSAGE_KEYS[$code] ?? null;
		$message = $key === null ? null : Loc::getMessage($key);

		return new Error((string)($message ?? $code), $code);
	}

	private function getCurrentUserId(): int
	{
		return (int)($this->getCurrentUser()?->getId() ?? 0);
	}
}
