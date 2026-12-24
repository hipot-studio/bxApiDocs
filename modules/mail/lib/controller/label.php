<?php

namespace Bitrix\Mail\Controller;

use Bitrix\Mail\Helper\Label\LabelsFeature;
use Bitrix\Mail\Internal\Service\Label\LabelRuleService;
use Bitrix\Mail\Internal\Service\Label\LabelService;
use Bitrix\Main\Engine\Action;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;

Loc::loadMessages(__FILE__);

class Label extends Controller
{
	private const ERROR_MESSAGE_KEYS = [
		LabelService::ERROR_ACCESS_DENIED => 'MAIL_LABEL_ERROR_ACCESS_DENIED',
		LabelService::ERROR_NOT_FOUND => 'MAIL_LABEL_ERROR_LABEL_NOT_FOUND',
		LabelService::ERROR_MAILBOX_MISMATCH => 'MAIL_LABEL_ERROR_LABEL_MAILBOX_MISMATCH',
		LabelService::ERROR_NAME_EMPTY => 'MAIL_LABEL_ERROR_LABEL_NAME_EMPTY',
		LabelService::ERROR_NAME_TOO_LONG => 'MAIL_LABEL_ERROR_LABEL_NAME_TOO_LONG',
		LabelService::ERROR_NAME_NOT_UNIQUE => 'MAIL_LABEL_ERROR_LABEL_NAME_NOT_UNIQUE',
		LabelService::ERROR_MAILBOX_ACCESS_DENIED => 'MAIL_LABEL_ERROR_MAILBOX_ACCESS_DENIED',
		LabelService::ERROR_LIMIT_EXCEEDED => 'MAIL_LABEL_ERROR_LABEL_LIMIT_EXCEEDED',
		LabelService::ERROR_BATCH_TOO_LARGE => 'MAIL_LABEL_ERROR_LABEL_BATCH_TOO_LARGE',
		LabelService::ERROR_COLOR_INVALID => 'MAIL_LABEL_ERROR_LABEL_COLOR_INVALID',
		// A label may be created together with its rules, so the answer of the rule domain reaches
		// this surface too. The phrases are its own: here they speak of a rule inside a form that is
		// creating a label, not of a rule saved on its own.
		LabelRuleService::ERROR_RULE_EMPTY => 'MAIL_LABEL_ERROR_RULE_EMPTY',
		LabelRuleService::ERROR_RULE_LIMIT_EXCEEDED => 'MAIL_LABEL_ERROR_RULE_LIMIT_EXCEEDED',
		LabelRuleService::ERROR_CONDITION_UNKNOWN => 'MAIL_LABEL_ERROR_RULE_CONDITION_UNKNOWN',
		LabelRuleService::ERROR_CONDITION_INVALID => 'MAIL_LABEL_ERROR_RULE_CONDITION_INVALID',
		LabelRuleService::ERROR_CONDITION_LIMIT_EXCEEDED => 'MAIL_LABEL_ERROR_RULE_CONDITION_LIMIT_EXCEEDED',
	];

	private ?LabelService $labelService = null;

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
		// Reading is open to POST as well: the only action transport of the mobile client sends POST,
		// so a GET-only read would be unreachable from it. The same shape as in Draft and
		// MessageConversation, the neighbouring controllers the mobile client already reads from.
		$read = [
			'+prefilters' => [
				new ActionFilter\HttpMethod([
					ActionFilter\HttpMethod::METHOD_GET,
					ActionFilter\HttpMethod::METHOD_POST,
				]),
			],
		];

		return [
			'list' => $read,
			'limits' => $read,
			'messageLabels' => $read,
			'commonMessageLabels' => [
				'+prefilters' => [
					new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
					new ActionFilter\Csrf(),
				],
			],
			'add' => [
				'+prefilters' => [
					new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
					new ActionFilter\Csrf(),
				],
			],
			'saveForm' => [
				'+prefilters' => [
					new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
					new ActionFilter\Csrf(),
				],
			],
			'update' => [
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
			'assign' => [
				'+prefilters' => [
					new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
					new ActionFilter\Csrf(),
				],
			],
			'unassign' => [
				'+prefilters' => [
					new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
					new ActionFilter\Csrf(),
				],
			],
		];
	}

	protected function processBeforeAction(Action $action)
	{
		if (!LabelsFeature::isEnabled())
		{
			$this->addError($this->localizeError(LabelService::ERROR_ACCESS_DENIED));

			return false;
		}

		return parent::processBeforeAction($action);
	}

	public function listAction(?int $mailboxId = null, bool $forMessageGrid = false): ?array
	{
		$userId = $this->getCurrentUserId();
		$service = $this->getLabelService();
		if (!$forMessageGrid)
		{
			return $this->respond($service->getList($userId, $mailboxId));
		}

		$result = $mailboxId === null
			? $service->getListForAllMail($userId)
			: $service->getListForMailboxGrid($userId, $mailboxId);

		return $this->respond($result);
	}

	/**
	 * @return array{limit: int, count: int}
	 */
	public function limitsAction(): array
	{
		return $this->getLabelService()->getLimitState($this->getCurrentUserId());
	}

	public function messageLabelsAction(string $id): array
	{
		return [
			'labelIds' => $this->getLabelService()->getMessageLabelIdsByCompositeId($this->getCurrentUserId(), $id),
		];
	}

	/**
	 * Labels attached to every message of the selection - the intersection, not the union.
	 *
	 * @param string[] $ids
	 */
	public function commonMessageLabelsAction(array $ids): array
	{
		return [
			'labelIds' => $this->getLabelService()->getCommonMessageLabelIds($this->getCurrentUserId(), $ids),
		];
	}

	/**
	 * A label may arrive with the rules it is created with: the form offers both at once, and the two
	 * are written together or not at all.
	 *
	 * @param mixed $rules Sets of conditions, one per rule. Validated here for a domain error response.
	 */
	public function addAction(string $name, int $mailboxId = 0, string $color = '', $rules = []): ?array
	{
		if (!is_array($rules))
		{
			$this->addError($this->localizeError(LabelRuleService::ERROR_CONDITION_INVALID));

			return null;
		}

		return $this->respond(
			$this->getLabelService()->add($this->getCurrentUserId(), $name, $mailboxId, $color, $rules),
		);
	}

	/**
	 * An omitted color keeps the one the label has now.
	 */
	public function updateAction(int $id, string $name, ?string $color = null): ?array
	{
		return $this->respond($this->getLabelService()->rename($this->getCurrentUserId(), $id, $name, $color));
	}

	/**
	 * @param mixed $deletedRuleIds Untyped for Engine binding, validated as an array below.
	 * @param mixed $rules Changed rules, each with conditions and an optional id.
	 */
	public function saveFormAction(
		int $id,
		string $name,
		?string $color = null,
		$deletedRuleIds = [],
		$rules = [],
	): ?array
	{
		if (!is_array($deletedRuleIds) || !is_array($rules))
		{
			$this->addError($this->localizeError(LabelRuleService::ERROR_CONDITION_INVALID));

			return null;
		}

		return $this->respond($this->getLabelService()->saveForm(
			$this->getCurrentUserId(), $id, $name, $color, $deletedRuleIds, array_values($rules),
		));
	}

	public function deleteAction(int $id): ?array
	{
		return $this->respond($this->getLabelService()->delete($this->getCurrentUserId(), $id));
	}

	public function assignAction(array $labelIds, array $ids): ?array
	{
		return $this->respond($this->getLabelService()->assign($this->getCurrentUserId(), $labelIds, $ids));
	}

	public function unassignAction(array $labelIds, array $ids): ?array
	{
		return $this->respond($this->getLabelService()->unassign($this->getCurrentUserId(), $labelIds, $ids));
	}

	protected function getLabelService(): LabelService
	{
		return $this->labelService ??= new LabelService();
	}

	private function respond(Result $result): ?array
	{
		if (!$result->isSuccess())
		{
			foreach ($result->getErrors() as $error)
			{
				$this->addError($this->localizeError((string)$error->getCode(), $error->getCustomData()));
			}

			return null;
		}

		return $result->getData();
	}

	/**
	 * $customData travels on: an error about a rule of a label being created names that rule, and the
	 * form has nowhere to show the message without it.
	 */
	private function localizeError(string $code, mixed $customData = null): Error
	{
		$key = self::ERROR_MESSAGE_KEYS[$code] ?? null;
		if (
			$code === LabelService::ERROR_NAME_TOO_LONG
			&& is_array($customData)
			&& ($customData['reason'] ?? null) === 'emoji'
		)
		{
			$key = 'MAIL_LABEL_ERROR_LABEL_NAME_TOO_LONG_EMOJI';
		}
		$replace = $code === LabelService::ERROR_LIMIT_EXCEEDED && is_array($customData)
			? ['#LIMIT#' => (int)($customData['limit'] ?? 0)]
			: null;
		$message = $key === null ? null : Loc::getMessage($key, $replace);

		return new Error((string)($message ?? $code), $code, $customData);
	}

	private function getCurrentUserId(): int
	{
		return (int)($this->getCurrentUser()?->getId() ?? 0);
	}
}

