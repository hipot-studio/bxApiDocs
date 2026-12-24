<?php
namespace Bitrix\AI\Controller;

use Bitrix\AI\Context;
use Bitrix\AI\Engine;
use Bitrix\AI\Facade\User;
use Bitrix\AI\Engine\ResponseFormat;
use Bitrix\AI\Public\Service\CompanyQuotaModeService;
use Bitrix\Crm\Public\Service\CopilotEditorAccess;
use Bitrix\Landing\Public\Service\CopilotEditorAccess as LandingCopilotEditorAccess;
use Bitrix\Main\Context as HttpContext;
use Bitrix\Main\Engine\Action;
use Bitrix\Main\Engine\ActionFilter\Csrf;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Tasks\Integration\AI\Settings as TasksAiSettings;

abstract class Controller extends \Bitrix\Main\Engine\Controller
{
	protected ?string $category = null;
	protected Context $context;

	/**
	 * Returns agreement's data.
	 *
	 * @param array $parameters Parameters with context.
	 * @return array|null
	 */
	public function agreementAction(array $parameters = []): ?array
	{
		if (!empty($this->getErrors()) || empty($this->context) || !$this->category)
		{
			return null;
		}

		$engine = Engine::getByCategory($this->category, $this->context);
		if (!$engine)
		{
			return null;
		}

		$agreement = $engine->getAgreement();
		if ($agreement)
		{
			return [
				'accepted' => $agreement->isAcceptedByContext($this->context),
				'title' => $agreement->getTitle(),
				'text' => $agreement->getText(),
				'inTariff' => $engine->inTariff(),
			];
		}

		return null;
	}

	/**
	 * Accepts agreement by current user.
	 *
	 * @param string $engineCode
	 * @param array $parameters Parameters with context.
	 * @return bool
	 */
	public function acceptationAction(string $engineCode, array $parameters = []): bool
	{
		if (!empty($this->getErrors()) || empty($this->context) || !$this->category)
		{
			return false;
		}

		$engine = Engine::getByCode($engineCode, $this->context, $this->category);
		if (!$engine)
		{
			return false;
		}

		$agreement = $engine->getAgreement();
		if ($agreement)
		{
			return $agreement->acceptByContext($this->context);
		}

		return false;
	}

	/**
	 * Called before any Controller Action.
	 *
	 * @param Action $action
	 * @return bool
	 */
	protected function processBeforeAction(Action $action): bool
	{
		$parameters = (array)$action->getArguments()['parameters'] ?? [];

		$this->retrieveContext($parameters);
		if (
			isset($this->context)
			&& $this->context->getModuleId() === 'tasks'
			&& $this->getScope() === self::SCOPE_AJAX
			&& strcasecmp($action->getName(), 'completions') === 0
			&& CompanyQuotaModeService::requiresClientAuthorization($this->context)
			&& !$this->validateTaskCompletionRequest()
		)
		{
			return false;
		}

		return parent::processBeforeAction($action);
	}

	private function validateTaskCompletionRequest(): bool
	{
		if (!$this->getRequest()->isPost())
		{
			$this->addError(new Error('POST method is required.', 'invalid_request_method'));

			return false;
		}

		if (!check_bitrix_sessid())
		{
			$token = bitrix_sessid();
			HttpContext::getCurrent()->getResponse()->addHeader(Csrf::HEADER_WITH_NEW_CSRF, $token);
			$this->addError(new Error('Invalid csrf token', Csrf::ERROR_INVALID_CSRF, ['csrf' => $token]));

			return false;
		}

		return true;
	}

	/**
	 * Checks current user has accepted agreement.
	 *
	 * @param Engine $engine Engine instance.
	 * @return bool
	 */
	protected function checkAgreementAccepted(Engine $engine): bool
	{
		if ($engine->getAgreement() && !$engine->getAgreement()->isAcceptedByContext($this->context))
		{
			$this->addError(new Error('You must accept Agreement.', 'AGREEMENT_IS_NOT_ACCEPTED', [
				'title' => $engine->getAgreement()->getTitle(),
				'text' => $engine->getAgreement()->getText(),
			]));
			return false;
		}

		return true;
	}

	/**
	 * Parses string and returns true if its human equivalent of true.
	 * (true / 'true' / 'y' / 1)
	 *
	 * @param string|bool $value Raw value.
	 * @return bool
	 */
	protected function isTrue(string|bool $value): bool
	{
		if (is_bool($value))
		{
			return $value;
		}
		if (!is_string($value))
		{
			return false;
		}

		$value = mb_strtolower($value);
		if ($value === 'true' || $value === 'y' || intval($value) > 0)
		{
			return true;
		}

		return false;
	}

	/**
	 * Parse number from integer-like string. Another values will become null
	 * @param mixed $value
	 * @return int|null
	 */
	protected function parseInt(mixed $value): ?int
	{
		if (is_int($value))
		{
			return $value;
		}

		if (is_string($value) && $value <> '')
		{
			return (int)$value;
		}

		return null;
	}

	/**
	 * Tries to retrieve parameters from request.
	 *
	 * @param array $parameters Request parameters.
	 * @return void
	 */
	private function retrieveContext(array $parameters): void
	{
		if (
			!isset($parameters['bx_module']) || !isset($parameters['bx_context'])
			|| !is_string($parameters['bx_module']) || !is_string($parameters['bx_context'])
		)
		{
			$this->addError(new Error('Missed required string parameters: `bx_module` or `bx_context`.'));
		}
		elseif (Context::isReservedForServer($parameters['bx_module'], $parameters['bx_context']))
		{
			$this->addError(new Error('Context is reserved for server requests.', 'CONTEXT_RESERVED'));
		}
		else
		{
			$this->context = new Context(
				$parameters['bx_module'],
				$parameters['bx_context'],
				User::getCurrentUserId(),
				ResponseFormat::fromString($parameters['response_format']),
			);
			$this->context->setParameters($parameters['bx_context_parameters'] ?? null);

			$featureCode = $parameters['bx_feature'] ?? null;
			if (is_string($featureCode))
			{
				$this->context->setFeatureCode($featureCode);
			}

			if (
				CompanyQuotaModeService::requiresClientAuthorization($this->context)
				&& !$this->canUseCompanyQuota()
			)
			{
				$this->addError(new Error('Access denied.', 'ACCESS_DENIED'));
			}
		}
	}

	private function canUseCompanyQuota(): bool
	{
		$context = $this->context;
		if ($context->getModuleId() === 'tasks')
		{
			return $this->canUseTasksCompanyQuota();
		}

		if ($context->getModuleId() === 'landing')
		{
			return $context->getUserId() > 0 && LandingCopilotEditorAccess::canUse(
				$context->getContextId(),
				$context->getFeatureCode(),
				$context->getParameters(),
			);
		}

		return Loader::includeModule('crm')
			&& class_exists(CopilotEditorAccess::class)
			&& CopilotEditorAccess::canUse(
				$context->getModuleId(),
				$context->getContextId(),
				$context->getFeatureCode(),
				$context->getUserId(),
			);
	}

	private function canUseTasksCompanyQuota(): bool
	{
		$context = $this->context;
		$feature = $context->getFeatureCode();
		$contextId = $context->getContextId();
		if ($context->getUserId() <= 0 || $feature === 'flow' || $contextId === 'flow')
		{
			return false;
		}

		// Task editors submit their own text. Use the same availability rules as the editor.
		$isComment = $feature === 'comments_task' || str_starts_with($contextId, 'comments_');

		return match ($this->category) {
			Engine::CATEGORIES['image'] => $isComment
				? TasksAiSettings::isImageCommentAvailable()
				: TasksAiSettings::isImageAvailable(),
			Engine::CATEGORIES['text'] => $isComment
				? TasksAiSettings::isTextCommentAvailable()
				: TasksAiSettings::isTextAvailable(),
			default => $isComment
				? TasksAiSettings::isTextCommentAvailable() || TasksAiSettings::isImageCommentAvailable()
				: TasksAiSettings::isTextAvailable() || TasksAiSettings::isImageAvailable(),
		};
	}
}
