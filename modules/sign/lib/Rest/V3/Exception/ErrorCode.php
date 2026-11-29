<?php

declare(strict_types=1);

namespace Bitrix\Sign\Rest\V3\Exception;

enum ErrorCode: string
{
	case AuthTypeNotAllowed = 'SIGN_REST_AUTH_TYPE_NOT_ALLOWED';
	case LegalAccessDenied = 'SIGN_B2E_LEGAL_ACCESS_DENIED';
	case LegalFieldsInvalid = 'SIGN_B2E_LEGAL_FIELDS_INVALID';
	case LegalUserInactive = 'SIGN_B2E_LEGAL_USER_INACTIVE';
	case LegalUserNotFound = 'SIGN_B2E_LEGAL_USER_NOT_FOUND';
	case LegalUserNotSupported = 'SIGN_B2E_LEGAL_USER_NOT_SUPPORTED';
	case ExternalSettingsFromIntegration = 'SIGN_B2E_EXTERNAL_SETTINGS_FROM_INTEGRATION';
	case TemplateFolderNotFound = 'SIGN_B2E_TEMPLATE_FOLDER_NOT_FOUND';
	case TemplateFoldersUnavailable = 'SIGN_B2E_TEMPLATE_FOLDERS_UNAVAILABLE';
	case MemberRoleNotResolved = 'SIGN_B2E_MEMBER_ROLE_NOT_RESOLVED';
	case ResponsibleNotAllowed = 'SIGN_B2E_RESPONSIBLE_NOT_ALLOWED';
	case SignerNotFound = 'SIGN_B2E_SIGNER_NOT_FOUND';
	case SigningServiceTemporaryError = 'SIGN_B2E_SIGNING_SERVICE_TEMPORARY_ERROR';
	case TemplateFileInvalid = 'SIGN_B2E_TEMPLATE_FILE_INVALID';
	case TemplateNotFound = 'SIGN_B2E_TEMPLATE_NOT_FOUND';
	case TemplateCompanyNotFound = 'SIGN_B2E_TEMPLATE_COMPANY_NOT_FOUND';
	case TemplatesUnavailable = 'SIGN_B2E_TEMPLATES_UNAVAILABLE';
	case B2eAccessDenied = 'SIGN_B2E_ACCESS_DENIED';
	case B2eTariffRestricted = 'SIGN_B2E_TARIFF_RESTRICTED';
	case B2eUnavailable = 'SIGN_B2E_UNAVAILABLE';
	case BatchNotSupported = 'SIGN_REST_BATCH_NOT_SUPPORTED';
	case ScopeRequired = 'SIGN_REST_SCOPE_REQUIRED';

	public function getStatus(): string
	{
		return match ($this)
		{
			self::AuthTypeNotAllowed,
			self::LegalAccessDenied,
			self::TemplateFoldersUnavailable,
			self::TemplatesUnavailable,
			self::B2eAccessDenied,
			self::B2eTariffRestricted,
			self::B2eUnavailable,
			self::ScopeRequired => \CRestServer::STATUS_FORBIDDEN,
			self::LegalFieldsInvalid,
			self::LegalUserInactive,
			self::LegalUserNotFound,
			self::LegalUserNotSupported,
			self::MemberRoleNotResolved,
			self::ResponsibleNotAllowed,
			self::SignerNotFound,
			self::BatchNotSupported => \CRestServer::STATUS_WRONG_REQUEST,
			self::ExternalSettingsFromIntegration,
			self::TemplateCompanyNotFound,
			self::TemplateFileInvalid => \CRestServer::STATUS_CONFLICT,
			self::TemplateFolderNotFound,
			self::TemplateNotFound => \CRestServer::STATUS_NOT_FOUND,
			self::SigningServiceTemporaryError => '503 Service Unavailable',
		};
	}

	public function getPhraseCode(): string
	{
		return 'SIGN_REST_V3_EXCEPTION_' . match ($this)
		{
			self::AuthTypeNotAllowed => 'AUTHTYPENOTALLOWEDEXCEPTION_MSG',
			self::LegalAccessDenied => 'LEGALACCESSDENIEDEXCEPTION_MSG',
			self::LegalFieldsInvalid => 'LEGALFIELDSINVALIDEXCEPTION_MSG',
			self::LegalUserInactive => 'LEGALUSERINACTIVEEXCEPTION_MSG',
			self::LegalUserNotFound => 'LEGALUSERNOTFOUNDEXCEPTION_MSG',
			self::LegalUserNotSupported => 'LEGALUSERNOTSUPPORTEDEXCEPTION_MSG',
			self::ExternalSettingsFromIntegration => 'EXTERNALSETTINGSFROMINTEGRATIONEXCEPTION_MSG',
			self::TemplateFolderNotFound => 'TEMPLATEFOLDERNOTFOUNDEXCEPTION_MSG',
			self::TemplateFoldersUnavailable => 'TEMPLATEFOLDERSUNAVAILABLEEXCEPTION_MSG',
			self::MemberRoleNotResolved => 'MEMBERROLENOTRESOLVEDEXCEPTION_MSG',
			self::ResponsibleNotAllowed => 'RESPONSIBLENOTALLOWEDEXCEPTION_MSG',
			self::SignerNotFound => 'SIGNERNOTFOUNDEXCEPTION_MSG',
			self::SigningServiceTemporaryError => 'SIGNINGSERVICETEMPORARYERROREXCEPTION_MSG',
			self::TemplateFileInvalid => 'TEMPLATEFILEINVALIDEXCEPTION_MSG',
			self::TemplateNotFound => 'TEMPLATENOTFOUNDEXCEPTION_MSG',
			self::TemplateCompanyNotFound => 'TEMPLATECOMPANYNOTFOUNDEXCEPTION_MSG',
			self::TemplatesUnavailable => 'TEMPLATESUNAVAILABLEEXCEPTION_MSG',
			self::B2eAccessDenied => 'B2EACCESSDENIEDEXCEPTION_MSG',
			self::B2eTariffRestricted => 'B2ETARIFFRESTRICTEDEXCEPTION_MSG',
			self::B2eUnavailable => 'B2EUNAVAILABLEEXCEPTION_MSG',
			self::BatchNotSupported => 'BATCHNOTSUPPORTEDEXCEPTION_MSG',
			self::ScopeRequired => 'SCOPEREQUIREDEXCEPTION_MSG',
		};
	}

	public function getField(): ?string
	{
		return match ($this)
		{
			self::TemplateFolderNotFound => 'id',
			self::MemberRoleNotResolved,
			self::SignerNotFound => 'signerUserId',
			self::ResponsibleNotAllowed => 'responsibleUserId',
			self::TemplateFileInvalid,
			self::TemplateCompanyNotFound,
			self::TemplateNotFound => 'templateUid',
			default => null,
		};
	}

	public function isLogged(): bool
	{
		return match ($this)
		{
			self::SigningServiceTemporaryError,
			self::TemplateFileInvalid => true,
			default => false,
		};
	}
}
