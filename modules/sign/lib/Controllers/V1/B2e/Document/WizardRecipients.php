<?php

namespace Bitrix\Sign\Controllers\V1\B2e\Document;

use Bitrix\Main;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Engine\AutoWire\Parameter;
use Bitrix\Main\Localization\Loc;
use Bitrix\Sign\Access\AccessController;
use Bitrix\Sign\Access\ActionDictionary;
use Bitrix\Sign\Access\Service\SelectorSourceAccessService;
use Bitrix\Sign\Agent\HandOut\IssueQueueAgent;
use Bitrix\Sign\Attribute;
use Bitrix\Sign\Config\Feature;
use Bitrix\Sign\Engine\Controller;
use Bitrix\Sign\Item\Document\Wizard\RunRequest;
use Bitrix\Sign\Item\Document\Wizard\HandOutCompanyContext;
use Bitrix\Sign\Item\Document\WizardRecipientComposition;
use Bitrix\Sign\Operation\Document\Wizard\Run;
use Bitrix\Sign\Operation\Document\Wizard\ValidateRecipientSelection;
use Bitrix\Sign\Repository\Document\WizardOperationRepository;
use Bitrix\Sign\Service\Sign\Document\Template\AccessService as TemplateAccessService;
use Bitrix\Sign\Service\Sign\MemberService;
use Bitrix\Sign\Service\Sign\Wizard\AcceptedDocumentGuard;
use Bitrix\Sign\Service\Sign\Wizard\RecipientCompositionPreviewService;
use Bitrix\Sign\Service\Sign\Wizard\RecipientCompositionService;
use Bitrix\Sign\Service\Sign\Wizard\WizardOperationService;
use Bitrix\Sign\Type\HandOut\DeliveryMethod;

final class WizardRecipients extends Controller
{
	public const ERROR_EMPTY = 'SIGN_WIZARD_RECIPIENTS_EMPTY';
	public const ERROR_INVALID = 'SIGN_WIZARD_RECIPIENTS_INVALID';
	public const ERROR_DELIVERY_UNAVAILABLE = 'SIGN_WIZARD_DELIVERY_UNAVAILABLE';
	public const ERROR_REQUEST_NOT_FOUND = 'SIGN_WIZARD_REQUEST_NOT_FOUND';
	public const WARNING_HAND_OUT_EMPTY = 'SIGN_WIZARD_HAND_OUT_EMPTY';
	public const WARNING_EXCLUDED = 'SIGN_WIZARD_RECIPIENTS_EXCLUDED';
	public const WARNING_OVERLAP = 'SIGN_WIZARD_RECIPIENTS_OVERLAP';

	private ?\Closure $runLauncher;
	private ?\Closure $statusLoader;
	private ?\Closure $findLoader;

	public function __construct(
		?Main\Request $request = null,
		private ?ValidateRecipientSelection $validator = null,
		private ?RecipientCompositionService $compositionService = null,
		private readonly ?int $currentUserId = null,
		private ?WizardOperationRepository $wizardOperationRepository = null,
		private ?WizardOperationService $wizardOperationService = null,
		?callable $runLauncher = null,
		?callable $statusLoader = null,
		?callable $findLoader = null,
		private readonly ?MemberService $memberService = null,
		private ?RecipientCompositionPreviewService $previewService = null,
	)
	{
		parent::__construct($request);
		$this->runLauncher = $runLauncher === null ? null : \Closure::fromCallable($runLauncher);
		$this->statusLoader = $statusLoader === null ? null : \Closure::fromCallable($statusLoader);
		$this->findLoader = $findLoader === null ? null : \Closure::fromCallable($findLoader);
	}

	protected function processBeforeAction(Main\Engine\Action $action): bool
	{
		if (!Feature::instance()->isHandOutWizardEnabled())
		{
			$this->addAccessDeniedError();

			return false;
		}

		return parent::processBeforeAction($action);
	}

	public function getAutoWiredParameters(): array
	{
		return [
			new Parameter(
				RunRequest::class,
				fn(string $className): RunRequest => $className::fromRequest($this->getRequest()),
			),
		];
	}

	/**
	 * @param array<array{entityType: string, entityId: int|string}> $signers
	 * @param array<array{entityType: string, entityId: int|string}> $recipients
	 * @param int[] $documentIds
	 * @param int[] $templateIds
	 */
	#[Attribute\ActionAccess(ActionDictionary::ACTION_B2E_HAND_OUT_RUN)]
	public function previewAction(
		array $signers = [],
		array $recipients = [],
		array $documentIds = [],
		array $templateIds = [],
		bool $excludeRejected = true,
		bool $includeExcluded = false,
		bool $enabled = false,
	): array
	{
		$validationResult = $this->getValidator()->validate(
			$signers,
			$recipients,
			$documentIds,
			$templateIds,
			$this->getCurrentUserId(),
			$enabled,
		);
		if (!$validationResult->isSuccess())
		{
			if (
				$validationResult->getErrorCollection()
					->getErrorByCode(ValidateRecipientSelection::ERROR_ACCESS_DENIED) !== null
			)
			{
				$this->addAccessDeniedError();
			}
			else
			{
				$this->addLocalizedError(self::ERROR_INVALID, 'ERROR_INVALID');
			}

			return [];
		}

		if ($signers === [] && (!$enabled || $recipients === []))
		{
			$this->addLocalizedError(self::ERROR_EMPTY, 'ERROR_EMPTY');

			return [];
		}

		/** @var \Bitrix\Sign\Item\Hr\EntitySelector\EntityCollection $signerEntities */
		$signerEntities = $validationResult->getData()['signers'];
		/** @var \Bitrix\Sign\Item\Hr\EntitySelector\EntityCollection $recipientEntities */
		$recipientEntities = $validationResult->getData()['recipients'];
		$compositionResult = $this->getCompositionService()->resolve(
			$signerEntities,
			$recipientEntities,
			$excludeRejected,
			$includeExcluded,
			$enabled,
		);
		if (!$compositionResult->isSuccess())
		{
			$this->addErrorsFromResult($compositionResult);

			return [];
		}

		/** @var WizardRecipientComposition $composition */
		$composition = $compositionResult->getData()['composition'];
		$this->previewService ??= new RecipientCompositionPreviewService();
		$preview = $this->previewService->present($composition, $this->getCurrentUserId());

		return $preview + [
			'canContinue' => $preview['signerCount'] > 0 || ($enabled && $preview['handOutCount'] > 0),
			'deliveryMethods' => [DeliveryMethod::Chat->value],
			'warnings' => $this->collectWarnings($preview, $enabled),
		];
	}

	#[Attribute\ActionAccess(ActionDictionary::ACTION_B2E_HAND_OUT_RUN)]
	public function prepareHandOutOnlyAction(
		array $signers = [],
		array $recipients = [],
		array $documentIds = [],
		bool $excludeRejected = true,
		bool $includeExcluded = false,
		bool $enabled = false,
	): array
	{
		try
		{
			$companyContext = HandOutCompanyContext::fromRequest($this->getRequest());
		}
		catch (Main\ArgumentException)
		{
			$this->addLocalizedError(self::ERROR_INVALID, 'ERROR_INVALID');

			return [];
		}
		if (!$enabled)
		{
			$this->addLocalizedError(self::ERROR_INVALID, 'ERROR_INVALID');

			return [];
		}
		$validation = $this->getValidator()->validate(
			$signers, $recipients, $documentIds, [], $this->getCurrentUserId(), true,
		);
		if (!$validation->isSuccess())
		{
			$this->addValidationError($validation);

			return [];
		}
		$access = $this->getValidator()->validateSigningAccess(
			$validation->getData()['documents'], $this->getCurrentUserId(),
		);
		if (!$access->isSuccess())
		{
			$this->addValidationError($access);

			return [];
		}
		$composition = $this->getCompositionService()->resolve(
			$validation->getData()['signers'], $validation->getData()['recipients'],
			$excludeRejected, $includeExcluded, true,
		);
		if (!$composition->isSuccess())
		{
			$this->addErrorsFromResult($composition);

			return [];
		}
		$result = ($this->memberService ?? $this->container->getMemberService())->prepareHandOutOnly(
			$validation->getData()['documents'], $composition->getData()['composition'],
			$companyContext,
		);
		if (!$result->isSuccess())
		{
			if ($result->getErrorCollection()->getErrorByCode(ValidateRecipientSelection::ERROR_INVALID) !== null
				|| $result->getErrorCollection()->getErrorByCode(ValidateRecipientSelection::ERROR_ACCESS_DENIED) !== null)
			{
				$this->addValidationError($result);
			}
			else
			{
				$this->addErrorsFromResult($result);
			}

			return [];
		}

		return ['prepared' => true];
	}

	#[Attribute\ActionAccess(ActionDictionary::ACTION_B2E_HAND_OUT_RUN)]
	public function runAction(RunRequest $request): array
	{
		if (!$request->isValid() || $request->templateIds() !== [])
		{
			$this->addLocalizedError(self::ERROR_INVALID, 'ERROR_INVALID');

			return [];
		}

		$validationResult = $this->getValidator()->validate(
			$request->signers(),
			$request->recipients(),
			$request->documentIds(),
			[],
			$this->getCurrentUserId(),
			$request->enabled(),
		);
		if (!$validationResult->isSuccess())
		{
			$this->addValidationError($validationResult);

			return [];
		}

		/** @var \Bitrix\Sign\Item\Hr\EntitySelector\EntityCollection $signerEntities */
		$signerEntities = $validationResult->getData()['signers'];
		/** @var \Bitrix\Sign\Item\Hr\EntitySelector\EntityCollection $recipientEntities */
		$recipientEntities = $validationResult->getData()['recipients'];
		$compositionResult = $this->getCompositionService()->resolve(
			$signerEntities,
			$recipientEntities,
			$request->excludeRejected(),
			$request->includeExcluded(),
			$request->enabled(),
		);
		if (!$compositionResult->isSuccess())
		{
			$this->addErrorsFromResult($compositionResult);

			return [];
		}

		/** @var WizardRecipientComposition $composition */
		$composition = $compositionResult->getData()['composition'];
		if ($composition->signerIds === [] && $composition->handOutIds === [])
		{
			$this->addLocalizedError(self::ERROR_EMPTY, 'ERROR_EMPTY');

			return [];
		}

		$signingAccessResult = $this->getValidator()->validateSigningAccess(
			$validationResult->getData()['documents'],
			$this->getCurrentUserId(),
		);
		if (!$signingAccessResult->isSuccess())
		{
			$this->addValidationError($signingAccessResult);

			return [];
		}

		$deliveryMethods = $composition->handOutIds === [] ? [] : $request->deliveryMethods();
		$methods = $this->parseDeliveryMethods($deliveryMethods);
		if ($methods === null || ($composition->handOutIds !== [] && !in_array(DeliveryMethod::Chat, $methods, true)))
		{
			$this->addLocalizedError(self::ERROR_DELIVERY_UNAVAILABLE, 'ERROR_DELIVERY_UNAVAILABLE');

			return [];
		}

		$payload = [
			'createdById' => $this->getCurrentUserId(),
			'requestId' => $request->requestId(),
			'documentIds' => $validationResult->getData()['documentIds'],
			'signerIds' => $composition->signerIds,
			'recipientIds' => $composition->handOutIds,
			'deliveryMethods' => array_map(static fn(DeliveryMethod $method): string => $method->value, $methods),
		];
		$runResult = $this->runLauncher === null
			? (new Run(
				createdById: $payload['createdById'],
				requestId: $payload['requestId'],
				documentIds: $payload['documentIds'],
				signerIds: $payload['signerIds'],
				recipientIds: $payload['recipientIds'],
				deliveryMethods: $methods,
				repository: $this->getWizardOperationRepository(),
			))->launch()
			: ($this->runLauncher)($payload);
		if (!$runResult->isSuccess())
		{
			$this->addRunErrors($runResult);

			return [];
		}
		$this->scheduleAcceptedOperation($payload['createdById'], $payload['requestId']);

		return $this->presentRunResponse($runResult->getData());
	}

	private function scheduleAcceptedOperation(int $authorId, string $requestId): void
	{
		Main\Application::getInstance()->addBackgroundJob(
			static function () use ($authorId, $requestId): void {
				$repository = new WizardOperationRepository();
				$operation = $repository->findByAuthorAndRequestId($authorId, $requestId);
				if ($operation === null || $operation['status'] !== 'queued')
				{
					return;
				}

				$operationId = (int)$operation['id'];
				$service = new WizardOperationService(repository: $repository);
				$service->resumeAutomatically($operationId);
				$operation = $repository->findById($operationId);
				if (
					$operation === null
					|| $operation['handOutState'] !== 'running'
					|| (int)($operation['handOutId'] ?? 0) < 1
				)
				{
					return;
				}

				IssueQueueAgent::run();
				$service->resumeAutomatically($operationId);
			},
		);
	}

	public function statusAction(string $requestId): array
	{
		if ($this->getCurrentUserId() < 1)
		{
			$this->addAccessDeniedError();

			return [];
		}

		$result = $this->statusLoader === null
			? $this->getWizardOperationService()->status($this->getCurrentUserId(), $requestId)
			: ($this->statusLoader)($this->getCurrentUserId(), $requestId);
		if (!$result->isSuccess())
		{
			$this->addRunErrors($result);

			return [];
		}

		return $this->presentRunResponse($result->getData());
	}

	/** @param int[] $documentIds */
	public function findByDocumentsAction(array $documentIds): ?array
	{
		$validationResult = $this->getValidator()->validate(
			[],
			[],
			$documentIds,
			[],
			$this->getCurrentUserId(),
			false,
		);
		if (!$validationResult->isSuccess())
		{
			$this->addValidationError($validationResult);

			return null;
		}

		$documentIds = $validationResult->getData()['documentIds'];
		if ($this->findLoader !== null)
		{
			$response = ($this->findLoader)($this->getCurrentUserId(), $documentIds);

			return $response === null ? null : $this->presentRunResponse($response);
		}

		$operation = $this->getWizardOperationRepository()->findByDocuments(
			$this->getCurrentUserId(),
			$documentIds,
		);
		if ($operation === null)
		{
			return null;
		}

		$status = $this->getWizardOperationService()->status(
			$this->getCurrentUserId(),
			(string)$operation['requestId'],
		);
		if (!$status->isSuccess())
		{
			$this->addRunErrors($status);

			return null;
		}

		return $this->presentRunResponse($status->getData());
	}

	private function getValidator(): ValidateRecipientSelection
	{
		if ($this->validator === null)
		{
			/** @var SelectorSourceAccessService $sourceAccessService */
			$sourceAccessService = Main\DI\ServiceLocator::getInstance()->get(SelectorSourceAccessService::class);
			$currentUserId = $this->getCurrentUserId();
			$this->validator = new ValidateRecipientSelection(
				$sourceAccessService,
				$this->container->getDocumentRepository(),
				$this->container->getDocumentTemplateRepository(),
				new TemplateAccessService(),
				new AccessController($currentUserId),
			);
		}

		return $this->validator;
	}

	private function getCompositionService(): RecipientCompositionService
	{
		return $this->compositionService ??= new RecipientCompositionService(
			$this->container->getMemberService(),
			$this->container->getSignersListService(),
		);
	}

	private function getWizardOperationRepository(): WizardOperationRepository
	{
		return $this->wizardOperationRepository ??= new WizardOperationRepository();
	}

	private function getWizardOperationService(): WizardOperationService
	{
		return $this->wizardOperationService ??= new WizardOperationService(
			repository: $this->getWizardOperationRepository(),
		);
	}

	private function getCurrentUserId(): int
	{
		return $this->currentUserId ?? (int)CurrentUser::get()->getId();
	}

	/**
	 * @param array{signerCount: int, handOutCount: int, excludedCount: int, overlapCount: int} $preview
	 * @return list<array{code: string, message: string}>
	 */
	private function collectWarnings(array $preview, bool $enabled): array
	{
		$warnings = [];
		if ($preview['excludedCount'] > 0)
		{
			$warnings[] = $this->warning(
				self::WARNING_EXCLUDED,
				'WARNING_EXCLUDED',
				$preview['excludedCount'],
			);
		}

		if ($preview['overlapCount'] > 0)
		{
			$warnings[] = $this->warning(
				self::WARNING_OVERLAP,
				'WARNING_OVERLAP',
				$preview['overlapCount'],
			);
		}

		if ($enabled && $preview['handOutCount'] === 0)
		{
			$warnings[] = $this->warning(self::WARNING_HAND_OUT_EMPTY, 'WARNING_HAND_OUT_EMPTY', 0);
		}

		return $warnings;
	}

	/** @return array{code: string, message: string} */
	private function warning(string $code, string $messageSuffix, int $count): array
	{
		return [
			'code' => $code,
			'message' => (string)Loc::getMessage(
				'SIGN_CONTROLLERS_V1_B2E_DOCUMENT_WIZARD_RECIPIENTS_' . $messageSuffix,
				['#COUNT#' => $count],
			),
		];
	}

	private function addLocalizedError(string $code, string $messageSuffix): void
	{
		$this->addError(new Main\Error(
			(string)Loc::getMessage('SIGN_CONTROLLERS_V1_B2E_DOCUMENT_WIZARD_RECIPIENTS_' . $messageSuffix),
			$code,
		));
	}

	private function addValidationError(Main\Result $result): void
	{
		if ($result->getErrorCollection()->getErrorByCode(ValidateRecipientSelection::ERROR_ACCESS_DENIED) !== null)
		{
			$this->addAccessDeniedError();

			return;
		}

		$this->addLocalizedError(self::ERROR_INVALID, 'ERROR_INVALID');
	}

	private function addRunErrors(Main\Result $result): void
	{
		foreach ($result->getErrors() as $error)
		{
			$code = $error->getCode() === AcceptedDocumentGuard::ERROR_DOCUMENT_ACCEPTED
				? Run::ERROR_COMPOSITION_CHANGED
				: $error->getCode();
			$suffix = match ($code)
			{
				self::ERROR_REQUEST_NOT_FOUND => 'ERROR_REQUEST_NOT_FOUND',
				Run::ERROR_REQUEST_CONFLICT => 'ERROR_REQUEST_CONFLICT',
				Run::ERROR_COMPOSITION_CHANGED => 'ERROR_COMPOSITION_CHANGED',
				Run::ERROR_INVALID_REQUEST => 'ERROR_INVALID',
				Run::ERROR_RECIPIENTS_EMPTY => 'ERROR_EMPTY',
				default => 'ERROR_INVALID',
			};
			$this->addError(new Main\Error(
				(string)Loc::getMessage(
					'SIGN_CONTROLLERS_V1_B2E_DOCUMENT_WIZARD_RECIPIENTS_' . $suffix,
				),
				$code,
				$error->getCustomData(),
			));
		}
	}

	/** @param string[] $deliveryMethods
	 * @return list<DeliveryMethod>|null
	 */
	private function parseDeliveryMethods(array $deliveryMethods): ?array
	{
		if (!array_is_list($deliveryMethods))
		{
			return null;
		}

		$methods = [];
		foreach ($deliveryMethods as $deliveryMethod)
		{
			if (!is_string($deliveryMethod))
			{
				return null;
			}
			$method = DeliveryMethod::tryFrom($deliveryMethod);
			if ($method !== DeliveryMethod::Chat)
			{
				return null;
			}
			$methods[$method->value] = $method;
		}

		return array_values($methods);
	}

	private function presentRunResponse(array $response): array
	{
		foreach (['signing', 'handOut'] as $branch)
		{
			if (!is_array($response[$branch]['errors'] ?? null))
			{
				continue;
			}
			$response[$branch]['errors'] = array_map(
				fn(mixed $error): array => $this->presentRunError($error, $branch),
				$response[$branch]['errors'],
			);
		}
		if (is_array($response['warnings'] ?? null))
		{
			$response['warnings'] = array_map($this->presentRunWarning(...), $response['warnings']);
		}

		return $response;
	}

	private function presentRunError(mixed $error, string $branch): array
	{
		$code = is_array($error) ? (string)($error['code'] ?? '') : strtok((string)$error, ':');
		$suffix = $branch === 'signing' ? 'ERROR_SIGNING_FAILED' : 'ERROR_HAND_OUT_FAILED';
		$result = is_array($error) ? $error : [];
		$result['code'] = $code;
		$result['message'] = (string)Loc::getMessage(
			'SIGN_CONTROLLERS_V1_B2E_DOCUMENT_WIZARD_RECIPIENTS_' . $suffix,
		);

		return $result;
	}

	private function presentRunWarning(mixed $warning): array
	{
		$code = is_array($warning) ? (string)($warning['code'] ?? '') : (string)$warning;
		$message = match ($code)
		{
			Run::WARNING_HAND_OUT_EMPTY => Loc::getMessage(
				'SIGN_CONTROLLERS_V1_B2E_DOCUMENT_WIZARD_RECIPIENTS_WARNING_HAND_OUT_EMPTY',
				['#COUNT#' => 0],
			),
			default => is_array($warning) ? (string)($warning['message'] ?? '') : '',
		};

		return ['code' => $code, 'message' => (string)$message];
	}
}
