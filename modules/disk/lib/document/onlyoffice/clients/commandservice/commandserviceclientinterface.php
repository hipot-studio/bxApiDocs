<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\OnlyOffice\Clients\CommandService;

use Bitrix\Main\Result;

interface CommandServiceClientInterface
{
	/** The server holds no document under the key: nobody is connected to it any more. */
	public const ERROR_DOCUMENT_KEY_NOT_FOUND = 'ONLYOFFICE_COMMAND_DOCUMENT_KEY_NOT_FOUND';
	/** The server answered the command with an error of another kind. */
	public const ERROR_COMMAND_FAILED = 'ONLYOFFICE_COMMAND_FAILED';
	/** The server gave no answer to read. */
	public const ERROR_SERVER_UNAVAILABLE = 'ONLYOFFICE_COMMAND_SERVER_UNAVAILABLE';

	/**
	 * Renames the document
	 * @link https://api.onlyoffice.com/docs/docs-api/additional-api/command-service/meta/
	 * @param string $documentKey Document identifier
	 * @param string $newName New document name
	 * @return Result
	 */
	public function rename(string $documentKey, string $newName): Result;

	/**
	 * Disconnects the users with the identifiers specified in the $userIds parameter from the document editing service.
	 * @link https://api.onlyoffice.com/docs/docs-api/additional-api/command-service/drop/
	 * @param string $documentKey Document identifier
	 * @param string[] $userIds Array of user identifiers
	 * @return Result
	 */
	public function drop(string $documentKey, array $userIds): Result;

	/**
	 * Asks the editor server to hand over the document it holds under the key, as a save of its own.
	 * @link https://api.onlyoffice.com/docs/docs-api/additional-api/command-service/forcesave/
	 * @param string $documentKey Document identifier
	 * @return Result
	 */
	public function forceSave(string $documentKey): Result;
}