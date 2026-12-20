<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice;

use Bitrix\Disk\Controller\ShortLink;
use Bitrix\Disk\Document\Vibeoffice\Logging\DiagnosticContext;
use Bitrix\Disk\Document\Vibeoffice\Logging\LoggerProvider;
use Bitrix\Disk\Internal\Service\UnifiedLink\ShortLinkOpening;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

final class OpenFailureScreen
{
	public const OPERATION_EXPIRED = 'open_operation_expired';
	private const PHRASE_PREFIX = 'DISK_FILE_EDITOR_VIBEOFFICE_';
	private const TEMPORARY_ADMISSION_CODES = [
		SessionRegistry::ERROR_CODE_BUSY,
		'vibeoffice_transition_busy',
		'vibeoffice_lock_timeout',
		'vibeoffice_open_deadline',
		'saving_in_progress',
	];

	public static function admissionCode(mixed $code): string
	{
		return is_string($code) && (OpenFailureCode::tryFrom($code) !== null || in_array($code, [
			...self::TEMPORARY_ADMISSION_CODES,
			HistoricalEditConfirmation::ERROR_CONFIRMATION_REQUIRED,
			HistoricalEditConfirmation::ERROR_CLOSE_UNPROVEN,
			self::OPERATION_EXPIRED,
			'vibeoffice_historical_confirmation_unavailable',
			'vibeoffice_access_denied',
			'open_access_revoked',
			'connection_binding_pending',
			SessionRegistry::ERROR_CODE_OPEN_SEALED,
			SessionRegistry::ERROR_CODE_OPEN_ATTEMPT_MISSING,
			'vibeoffice_view_refresh_failed',
			'vibeoffice_state_failed',
		], true)) ? $code : 'open_load_refused';
	}

	/** Navigation is built from the already authorized entry point. */
	public static function admissionParameters(
		Result $result,
		array $navigation = [],
		?string $traceId = null,
		?OpeningOperation $operation = null,
	): array
	{
		$diagnostic = self::diagnostic($result->getErrors()[0] ?? null, $traceId);
		if ($operation?->isExhausted() && in_array($diagnostic['code'], self::TEMPORARY_ADMISSION_CODES, true))
		{
			$diagnostic['code'] = self::OPERATION_EXPIRED;
		}
		try
		{
			LoggerProvider::get('disk.vibeoffice.open')->warning('vibeoffice admission refused', [
				'admission_code' => $diagnostic['code'],
				'trace_id' => $diagnostic['traceId'],
			]);
		}
		catch (\Throwable)
		{
			// A logging failure cannot prevent the fallback screen from being rendered.
		}
		$failureKind = match ($diagnostic['code'])
		{
			HistoricalEditConfirmation::ERROR_CLOSE_UNPROVEN => 'historical_close_unproven',
			self::OPERATION_EXPIRED => self::OPERATION_EXPIRED,
			default => null,
		};
		if ($failureKind !== null)
		{
			$navigation = self::stripTemporaryNavigation($navigation);

			return [
				'TEMPLATE' => 'cloud-error',
				'OPEN_FAILURE_KIND' => $failureKind,
				'OPEN_ADMISSION_FAILURE' => $diagnostic,
			] + $navigation;
		}
		$temporary = in_array($diagnostic['code'], self::TEMPORARY_ADMISSION_CODES, true)
			&& isset($navigation['OPEN_RETRY_URL'])
		;
		if (!$temporary)
		{
			$navigation = self::stripTemporaryNavigation($navigation);
		}

		return [
			'TEMPLATE' => $temporary ? 'saving' : 'cloud-error',
			'OPEN_ADMISSION_FAILURE' => $diagnostic,
		] + $navigation;
	}

	public static function confirmationParameters(
		Result $result,
		array $navigation,
		bool $retryConfirmation,
	): array
	{
		if (!$retryConfirmation)
		{
			$navigation = self::stripTemporaryNavigation($navigation);
		}
		$parameters = self::admissionParameters($result, $navigation);
		if (($parameters['OPEN_FAILURE_KIND'] ?? null) !== 'historical_close_unproven')
		{
			$parameters['TEMPLATE'] = $retryConfirmation ? 'saving' : 'historical-confirmation-unavailable';
		}

		return $parameters;
	}

	private static function stripTemporaryNavigation(array $navigation): array
	{
		unset(
			$navigation['OPEN_AUTOMATIC_RETRY_URL'],
			$navigation['OPEN_OPERATION_REMAINING_MS'],
			$navigation['CLOSED_OUTCOME_CONFIRMATION'],
		);
		$post = $navigation['OPEN_ADMISSION_RETRY_POST'] ?? null;
		if (is_array($post) && array_key_exists(HistoricalEditConfirmation::TOKEN_FIELD, $post))
		{
			unset($navigation['OPEN_ADMISSION_RETRY_POST']);
		}

		return $navigation;
	}

	public static function shortLinkNavigation(ShortLinkOpening $opening): array
	{
		$code = $opening->getCode();
		$url = $opening->getCanonicalUrl();

		return [
			'OPEN_RETRY_URL' => $url,
			'OPEN_ADMISSION_RETRY_POST' => [
				ShortLink::PARAM_CODE => $code,
				ShortLink::PARAM_OPERATION => ShortLink::OPERATION_MODE_TRANSITION,
				ShortLink::PARAM_REQUESTED_MODE => ShortLink::MODE_EDIT,
				'sessid' => bitrix_sessid(),
			],
			'OPEN_ADMISSION_VIEW_URL' => $url,
			'OPEN_ADMISSION_VIEW_POST' => [
				ShortLink::PARAM_CODE => $code,
				ShortLink::PARAM_OPERATION => ShortLink::OPERATION_CONTINUE,
				ShortLink::PARAM_REQUESTED_MODE => ShortLink::MODE_VIEW,
			],
		];
	}

	public static function diagnostic(?Error $error, ?string $traceId): array
	{
		return [
			'code' => self::admissionCode($error?->getCode()),
			'traceId' => $traceId ?? DiagnosticContext::createTraceId(),
		];
	}

	public static function forKind(string $kind, ?string $failureKind = null, bool $isEdit = false): array
	{
		$screen = match ($kind)
		{
			'connecting' => self::screen($kind, 'CONNECTING', true, false, ['download']),
			'historical-confirmation-unavailable' => self::screen(
				$kind, 'HISTORICAL_CONFIRMATION_UNAVAILABLE', false, false, ['retry', 'view', 'return'],
			),
			'suspended' => self::screen($kind, 'SUSPENDED', false, false, ['return']),
			'large-file' => self::screen($kind, 'LARGE_FILE', true, true, ['download']),
			'filetype-not-editable' => self::screen($kind, 'FILETYPE_NOT_EDITABLE', true, false, ['view']),
			'unsupported-filetype' => self::screen($kind, 'UNSUPPORTED_FILETYPE', true),
			'filetype-mismatch' => self::screen($kind, 'FILETYPE_MISMATCH', true, false, ['return']),
			'open-413-other' => self::screen($kind, 'OPEN_413_OTHER', false, false, ['return']),
			'open-422-other' => self::screen($kind, 'OPEN_422_OTHER', false, false, ['return']),
			'no-capacity' => self::screen(
				$kind,
				$isEdit ? 'NO_CAPACITY_EDIT' : 'NO_CAPACITY_VIEW',
				false,
				false,
				['retry', 'return'],
			),
			'pull-timeout' => self::screen($kind, 'CLOUD_ERROR_COMMON', true, false, ['retry', 'download']),
			'limit-exceeded' => self::screen($kind, 'LIMIT', false),
			'not-found' => self::screen($kind, 'CLOUD_ERROR_COMMON', false),
			default => self::screen('cloud-error', 'CLOUD_ERROR_COMMON', false),
		};

		if ($screen['kind'] === 'cloud-error')
		{
			if ($failureKind === 'save_refused')
			{
				$screen['title'] = self::PHRASE_PREFIX . 'SAVE_REFUSED_TITLE';
				$screen['description'] = self::PHRASE_PREFIX . 'SAVE_REFUSED_DESCR';
				$screen['reasonLabel'] = self::PHRASE_PREFIX . 'SAVE_REFUSED_REASON';
				$screen['actions'] = ['saved-view', 'view', 'return'];
			}
			elseif ($failureKind === 'closed_outcome_unknown')
			{
				$screen['title'] = self::PHRASE_PREFIX . 'CLOSED_OUTCOME_TITLE';
				$screen['description'] = self::PHRASE_PREFIX . 'CLOSED_OUTCOME_DESCR';
				$screen['actions'] = ['confirm', 'saved-view', 'view', 'return'];
			}
			elseif ($failureKind === 'historical_close_unproven')
			{
				$screen['title'] = self::PHRASE_PREFIX . 'HISTORICAL_CONFIRMATION_UNAVAILABLE_TITLE';
				$screen['description'] = self::PHRASE_PREFIX . 'HISTORICAL_CLOSE_UNPROVEN_DESCR';
				$screen['actions'] = ['retry', 'saved-view', 'view', 'return'];
			}
			elseif ($failureKind === 'open_operation_expired')
			{
				$screen['title'] = self::PHRASE_PREFIX . 'OPEN_EXPIRED_TITLE';
				$screen['description'] = self::PHRASE_PREFIX . 'OPEN_EXPIRED_DESCR';
				$screen['actions'] = ['retry'];
			}
			elseif ($failureKind === 'open_operation_stuck')
			{
				$screen['title'] = self::PHRASE_PREFIX . 'OPEN_EXPIRED_TITLE';
				$screen['description'] = self::PHRASE_PREFIX . 'OPEN_413_OTHER_DESCR';
				$screen['actions'] = ['return'];
			}
			elseif (in_array($failureKind, ['connection_binding_pending', SessionRegistry::ERROR_CODE_OPEN_SEALED], true))
			{
				$screen['title'] = self::PHRASE_PREFIX . 'OPEN_UNRESOLVED_TITLE';
				$screen['description'] = self::PHRASE_PREFIX . 'OPEN_RECOVERY_BINDING_DESCR';
				$screen['actions'] = ['retry', 'return'];
			}
			elseif ($failureKind === SessionRegistry::ERROR_CODE_OPEN_ATTEMPT_MISSING)
			{
				$screen['title'] = self::PHRASE_PREFIX . 'OPEN_UNRESOLVED_TITLE';
				$screen['description'] = self::PHRASE_PREFIX . 'OPEN_RECOVERY_STATE_MISSING_DESCR';
				$screen['actions'] = ['download', 'return'];
			}
			elseif ($failureKind === SessionRegistry::ERROR_CODE_OPEN_UNRESOLVED)
			{
				$screen['title'] = self::PHRASE_PREFIX . 'OPEN_UNRESOLVED_TITLE';
				$screen['description'] = self::PHRASE_PREFIX . 'OPEN_UNRESOLVED_DESCR';
				$screen['actions'] = ['retry'];
			}
		}

		return $screen;
	}

	public static function isGeneric(array $screen): bool
	{
		return $screen['title'] === self::PHRASE_PREFIX . 'CLOUD_ERROR_COMMON_TITLE';
	}

	private static function screen(
		string $kind,
		string $phrase,
		bool $fileName,
		bool $fileSize = false,
		array $actions = [],
	): array
	{
		return [
			'kind' => $kind,
			'title' => self::PHRASE_PREFIX . $phrase . '_TITLE',
			'description' => self::PHRASE_PREFIX . $phrase . ($phrase === 'LIMIT' ? '_DESC' : '_DESCR'),
			'fileName' => $fileName,
			'fileSize' => $fileSize,
			'actions' => $actions,
		];
	}
}
