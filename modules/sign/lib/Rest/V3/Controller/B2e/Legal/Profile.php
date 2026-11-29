<?php

declare(strict_types=1);

namespace Bitrix\Sign\Rest\V3\Controller\B2e\Legal;

use Bitrix\Main;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Main\Request;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Attribute\McpTool;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Exception\Internal\InternalException;
use Bitrix\Rest\V3\Exception\RestException;
use Bitrix\Rest\V3\Exception\Validation\RequestValidationException;
use Bitrix\Rest\V3\Interaction\Response\GetResponse;
use Bitrix\Sign\Config\LegalInfo;
use Bitrix\Sign\Config\Storage;
use Bitrix\Sign\Rest\V3\Attribute\RequiresKeyScope;
use Bitrix\Sign\Rest\V3\DomainExceptionMapper;
use Bitrix\Sign\Rest\V3\Dto\B2e\LegalProfileDto;
use Bitrix\Sign\Rest\V3\Exception\ErrorCode;
use Bitrix\Sign\Rest\V3\Exception\SignRestException;
use Bitrix\Sign\Rest\V3\Request\B2e\UpdateLegalProfileRequest;
use Bitrix\Sign\Rest\V3\Service\B2e\LegalErrorRegistry;
use Bitrix\Sign\Rest\V3\SignRestController;
use Bitrix\Sign\Service\B2e\LegalInfo\LegalFieldCatalog;
use Bitrix\Sign\Service\B2e\LegalInfo\LegacyUserFieldAdapter;
use Bitrix\Sign\Service\B2e\LegalInfo\UpdateUserLegalProfileFactory;
use Bitrix\Sign\Service\Container;
use Psr\Log\LoggerInterface;

/**
 * Personal data is written only by a key that holds the user scope on top of the scope of the method.
 * A write leaves no line in the event log of the portal; an internal failure of it is logged by the
 * module with the class and the code of its cause only.
 */
#[DtoType(LegalProfileDto::class)]
#[RequiresKeyScope('user')]
final class Profile extends SignRestController
{
	private const METHOD_NAME = 'sign.b2e.legal.profile.update';

	private readonly LoggerInterface $logger;

	/**
	 * The dispatcher builds the controller with the request alone (ControllerBuilder::build()), so the
	 * logger is injectable and defaults to the one of the module.
	 */
	public function __construct(?Request $request = null, ?LoggerInterface $logger = null)
	{
		$this->logger = $logger ?? Container::instance()->getLogger('Rest');

		parent::__construct($request);
	}

	#[Title('Write legal fields of a user')]
	#[Description(
		'Writes the passed legal fields of an active employee or a user without a department in one '
		. 'transaction: either every value is written or none is. The values are checked by the format '
		. 'of each field; a refused field is named in error.validation with its reason. The answer '
		. 'holds the codes of the written fields and never their values. The key needs the scope user '
		. 'on top of sign.b2e. fields takes from 1 to ' . LegalFieldCatalog::MAX_WRITTEN_FIELD_COUNT
		. ' codes of the fields sign.b2e.legal.field.list returns. An address must not contain the character |.'
	)]
	// Personal data of another user must not be written by a command injected into a dialog with an
	// assistant, and an assistant call bypasses the key and its scopes.
	#[McpTool(export: false)]
	public function updateAction(
		UpdateLegalProfileRequest $request,
		UpdateUserLegalProfileFactory $operationFactory,
		LegacyUserFieldAdapter $userFields,
	): GetResponse
	{
		try
		{
			$this->checkFieldKeys(array_keys($request->fields));

			$result = $operationFactory->create($request->userId, $request->fields)->launch();
			if (!$result->isSuccess())
			{
				throw $this->createRefusal($result);
			}

			$profile = LegalProfileDto::create();
			$profile->userId = $request->userId;
			$profile->updated = $result->getData()['updated'];

			return new GetResponse($profile);
		}
		catch (SignRestException|RequestValidationException|InternalException $refusal)
		{
			// an internal error of the operation is logged by createRefusal() with the cause it reported
			throw $refusal;
		}
		catch (\Throwable $exception)
		{
			$this->logFailure($exception::class, $exception->getCode());

			// the original text may quote a value, so it reaches neither the answer nor the error log
			throw new InternalException(new \RuntimeException('The legal fields of a user are not written'));
		}
		finally
		{
			$userFields->resetException();
		}
	}

	protected function checkAvailability(): void
	{
		if (!Storage::instance()->isB2eAvailable())
		{
			throw SignRestException::fromCode(ErrorCode::B2eUnavailable);
		}
	}

	/**
	 * The key owner must be a person: the system account of REST takes over the webhook of a fired employee
	 * together with the groups, and so the rights, of the former owner.
	 */
	protected function checkActionRights(string $action): void
	{
		$keyOwnerId = (int)$this->getCurrentUser()?->getId();
		if (!$this->isPerson($keyOwnerId) || !LegalInfo::canEdit($keyOwnerId))
		{
			throw SignRestException::fromCode(ErrorCode::LegalAccessDenied);
		}
	}

	/**
	 * A key of the request may be anything, a value included, so a refused key is never quoted.
	 *
	 * @param list<int|string> $requestKeys
	 */
	private function checkFieldKeys(array $requestKeys): void
	{
		$isValid = count($requestKeys) <= LegalFieldCatalog::MAX_WRITTEN_FIELD_COUNT;
		foreach ($requestKeys as $key)
		{
			$isValid = $isValid && is_string($key) && preg_match(LegalFieldCatalog::FIELD_CODE_PATTERN, $key) === 1;
		}

		if (!$isValid)
		{
			throw new RequestValidationException([
				new Main\Error(
					new LocalizableMessage(
						'SIGN_REST_V3_CONTROLLER_B2E_LEGAL_PROFILE_FIELD_KEYS_INVALID',
						['#COUNT#' => LegalFieldCatalog::MAX_WRITTEN_FIELD_COUNT],
					),
					'fields',
				),
			]);
		}
	}

	/**
	 * An internal error of the operation is logged here with the class and the code of its cause, and
	 * answered without details.
	 */
	private function createRefusal(Main\Result $result): RestException
	{
		$mapper = new DomainExceptionMapper(new LegalErrorRegistry());
		$mapper->setLogger($this->logger);
		$exception = $mapper->toRestException($result);
		if (!$exception instanceof InternalException)
		{
			return $exception;
		}

		$failure = ($result->getErrors()[0] ?? null)?->getCustomData() ?? [];
		$exceptionCode = $failure['exceptionCode'] ?? 0;
		$this->logFailure(
			(string)($failure['exceptionClass'] ?? InternalException::class),
			is_int($exceptionCode) || is_string($exceptionCode) ? $exceptionCode : 0,
		);

		return $exception;
	}

	/**
	 * The text of the exception may quote a value, and the user is the subject of personal data, so
	 * the line tells the cause by its class and code alone.
	 */
	private function logFailure(string $exceptionClass, int|string $exceptionCode): void
	{
		$this->logger->error(
			'The legal fields of a user are not written by {method}: {exceptionClass}, code {exceptionCode}',
			[
				'method' => self::METHOD_NAME,
				'exceptionClass' => $exceptionClass,
				'exceptionCode' => $exceptionCode,
			],
		);
	}
}
