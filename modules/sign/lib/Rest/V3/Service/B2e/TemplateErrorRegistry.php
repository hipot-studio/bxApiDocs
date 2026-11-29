<?php

declare(strict_types=1);

namespace Bitrix\Sign\Rest\V3\Service\B2e;

use Bitrix\Main;
use Bitrix\Sign\Operation\Document\Template\Send;
use Bitrix\Sign\Operation\Document\Template\SetupTemplateMembers;
use Bitrix\Sign\Rest\V3\DomainErrorRegistry;
use Bitrix\Sign\Rest\V3\Exception\ErrorCode;
use Bitrix\Sign\Rest\V3\Exception\SignRestException;
use Bitrix\Sign\Type\Api\TransportErrorCode;
use Bitrix\Sign\Type\Integration\Rest\TemplateSendErrorCode;

/**
 * Refusals of sending a document by a template.
 *
 * Only the code of a domain error is read: its text may name the employee and never reaches the answer.
 */
final class TemplateErrorRegistry implements DomainErrorRegistry
{
	/**
	 * The upload of the copy found no file of the blank: the signing service answers NO_FILES to an empty
	 * list, sign refuses a file without content with FILE_EMPTY (Service\Sign\DocumentService::upload()).
	 */
	private const TEMPLATE_FILE_ERROR_CODES = ['NO_FILES', 'FILE_EMPTY'];

	public function map(Main\Error $error): ?SignRestException
	{
		$code = (string)$error->getCode();

		$templateSendCode = TemplateSendErrorCode::tryFrom($code);
		if ($templateSendCode !== null)
		{
			return match ($templateSendCode)
			{
				TemplateSendErrorCode::TEMPLATE_NOT_FOUND => SignRestException::fromCode(ErrorCode::TemplateNotFound),
				TemplateSendErrorCode::SIGNER_NOT_FOUND => SignRestException::fromCode(ErrorCode::SignerNotFound),
				TemplateSendErrorCode::RESPONSIBLE_NOT_ALLOWED => SignRestException::fromCode(
					ErrorCode::ResponsibleNotAllowed,
				),
			};
		}

		if (TransportErrorCode::tryFrom($code) !== null)
		{
			return SignRestException::fromCode(
				ErrorCode::SigningServiceTemporaryError,
				previous: new Main\SystemException("Transport error of the signing service: {$code}"),
			);
		}

		if (in_array($code, self::TEMPLATE_FILE_ERROR_CODES, true))
		{
			return SignRestException::fromCode(
				ErrorCode::TemplateFileInvalid,
				previous: new Main\SystemException("The blank of the template has no file to upload: {$code}"),
			);
		}

		return match ($code)
		{
			'COMPANY_DOESNT_EXIST' => SignRestException::fromCode(ErrorCode::TemplateCompanyNotFound),
			Send::ERROR_CODE_EXTERNAL_FIELD_FROM_INTEGRATION => SignRestException::fromCode(
				ErrorCode::ExternalSettingsFromIntegration,
				field: self::getRefusedField($error),
			),
			SetupTemplateMembers::ERROR_CODE_MEMBER_WITH_ROLE_NOT_FOUND => SignRestException::fromCode(
				ErrorCode::MemberRoleNotResolved,
			),
			default => null,
		};
	}

	private static function getRefusedField(Main\Error $error): ?string
	{
		$customData = $error->getCustomData();
		$field = is_array($customData) ? ($customData['field'] ?? null) : null;

		return is_string($field) && $field !== '' ? $field : null;
	}
}
