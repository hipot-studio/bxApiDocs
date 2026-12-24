<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Service\Marketing\Manifest;

/**
 * What ManifestDeclarationSource found at one path: a path skipped, a file not read, a document turned away
 * whole, or a document read, with the banners it turned away and the declarations it accepted.
 *
 * @phpstan-import-type NormalizedBanner from BannerParser
 */
final readonly class ManifestFileEvent
{
	/** The path names no .json file of ManifestDirectory::Banners; the file is not read. */
	public const STATE_SKIPPED = 'skipped';
	/** The file cannot be read. */
	public const STATE_UNREAD = 'unread';
	/** The document has a fault of its own; no banner of it is checked. */
	public const STATE_REJECTED = 'rejected';
	/** Every banner of the document is checked. */
	public const STATE_READ = 'read';

	/**
	 * @param mixed $path the path as it was listed or given
	 * @param string $state one of the STATE_* constants
	 * @param ManifestDocument|null $document the check of the document, when the file was read
	 * @param list<array{index: int, code: ?string, fault: ManifestException}> $refusals every banner turned away,
	 *     in the order of the document: its index, its code when it is a string, and its first fault
	 * @param list<NormalizedBanner> $accepted the checked form of every banner accepted, in the order of the
	 *     document, repeated codes among them
	 */
	public function __construct(
		public mixed $path,
		public string $state,
		public ?ManifestDocument $document = null,
		public array $refusals = [],
		public array $accepted = [],
	)
	{
	}
}
