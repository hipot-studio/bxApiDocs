<?php

namespace Bitrix\Main\Mail\Smtp;

use PHPMailer\PHPMailer\SMTP;

/**
 * @internal
 *
 * Tells a server that could not be reached from one that was reached but failed the TLS handshake of an
 * implicit TLS port or the greeting: PHPMailer reports both as a failed connection.
 */
class PinnedEndpointSmtp extends SMTP
{
	protected bool $serverUnreachable = false;

	public function connect($host, $port = null, $timeout = 30, $options = [])
	{
		$connected = parent::connect($host, $port, $timeout, $options);
		// the socket error number is kept only when the socket itself was not opened; a failed TLS handshake has none
		$this->serverUnreachable = !$connected && (int)($this->getError()['smtp_code'] ?? 0) !== 0;

		return $connected;
	}

	public function isServerUnreachable(): bool
	{
		return $this->serverUnreachable;
	}
}
