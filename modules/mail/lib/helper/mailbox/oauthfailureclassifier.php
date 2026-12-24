<?php

declare(strict_types=1);

namespace Bitrix\Mail\Helper\Mailbox;

final class OAuthFailureClassifier
{
	/**
	 * Classifies normalized evidence from a failed synchronization attempt.
	 *
	 * @return array{category: string, reasonCode: string}
	 */
	public function classify(OAuthFailureContext $context): array
	{
		if ($context->provider === 'office365')
		{
			if (
				in_array($context->microsoftCode, [90094, 900941], true)
				|| $context->oauthError === 'admin_consent_required'
			)
			{
				return $this->createDecision('restriction', 'admin_consent');
			}

			if ($context->microsoftCode === 7000112)
			{
				return $this->createDecision('restriction', 'app_blocked');
			}
		}

		if ($context->providerRestricted && in_array($context->provider, ['yandex', 'mailru'], true))
		{
			return $this->createDecision('restriction', 'provider_settings');
		}

		if ($context->transportFailure)
		{
			return $this->createDecision('temporary', 'transport');
		}

		if (
			$context->httpStatus === 429
			|| ($context->httpStatus >= 500 && $context->httpStatus <= 599)
			|| in_array($context->oauthError, ['temporarily_unavailable', 'server_error'], true)
		)
		{
			return $this->createDecision('temporary', 'provider_unavailable');
		}

		if (
			($context->provider === 'office365'
				&& in_array($context->oauthError, ['invalid_grant', 'interaction_required', 'login_required'], true))
			|| ($context->provider === 'google' && $context->oauthError === 'invalid_grant')
		)
		{
			return $this->createDecision('reconnect', 'interaction_required');
		}

		if ($context->refreshRequired && (!$context->refreshPresent || !$context->refreshSupported))
		{
			return $this->createDecision('reconnect', 'refresh_unavailable');
		}

		return $this->createDecision('unknown', 'unclassified');
	}

	private function createDecision(string $category, string $reasonCode): array
	{
		return [
			'category' => $category,
			'reasonCode' => $reasonCode,
		];
	}
}
