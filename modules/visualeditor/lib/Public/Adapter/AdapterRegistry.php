<?php

namespace Bitrix\VisualEditor\Public\Adapter;

use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Diag\ExceptionHandlerLog;
use Bitrix\Main\Event;
use Bitrix\Main\InvalidOperationException;
use Bitrix\Main\SystemException;
use Throwable;

final class AdapterRegistry
{
	private array $adapters = [];
	private bool $initialized = false;
	private bool $collecting = false;

	/**
	 * Registers an adapter without replacing existing registrations.
	 *
	 * @param string $adapterId
	 * @param EditorAdapterInterface $adapter
	 * @return void
	 */
	public function register(string $adapterId, EditorAdapterInterface $adapter): void
	{
		if (preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]*$/D', $adapterId) !== 1)
		{
			$this->rejectRegistration(new ArgumentException('Invalid editor adapter ID.', 'adapterId'));

			return;
		}

		if (isset($this->adapters[$adapterId]))
		{
			$this->rejectRegistration(new InvalidOperationException('Editor adapter ID is already registered.'));

			return;
		}

		$this->adapters[$adapterId] = $adapter;
	}

	/**
	 * Resolves an adapter after collecting consumer registrations once.
	 *
	 * @param string $adapterId
	 * @return EditorAdapterInterface|null
	 */
	public function get(string $adapterId): ?EditorAdapterInterface
	{
		if (!$this->initialized)
		{
			$this->initialized = true;
			$this->collecting = true;
			try
			{
				(new Event('visualeditor', 'onRegisterEditorAdapters', ['registry' => $this]))->send();
			}
			finally
			{
				$this->collecting = false;
			}
		}

		return $this->adapters[$adapterId] ?? null;
	}

	private function rejectRegistration(SystemException $exception): void
	{
		if (!$this->collecting)
		{
			throw $exception;
		}

		$ignoreUserAbort = ignore_user_abort();
		try
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception, ExceptionHandlerLog::CAUGHT_EXCEPTION);
		}
		catch (Throwable)
		{
			// The file logger may throw before restoring the request's abort mode.
			ignore_user_abort((bool)$ignoreUserAbort);
		}
	}
}
