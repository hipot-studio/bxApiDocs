<?php

declare(strict_types=1);

namespace Bitrix\Mail\Smtp;

enum AuthOutcome: string
{
	case Success = 'success';
	case Failure = 'failure';
	case Unknown = 'unknown';

	/**
	 * Returns the authentication status without server response data.
	 *
	 * @return string
	 */
	public function getStatus(): string
	{
		return $this->value;
	}
}
