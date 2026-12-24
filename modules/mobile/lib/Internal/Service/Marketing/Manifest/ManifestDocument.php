<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Service\Marketing\Manifest;

/**
 * What ManifestDocumentCheck::check() finds in a manifest: either the one fault that turns the document away
 * whole, or the nodes of its banners, none of them checked yet.
 */
final readonly class ManifestDocument
{
	/** The document is not JSON. */
	public const FAULT_JSON = 'json';
	/** The JSON is not a manifest: not an object, a schema version not supported or no list of banners. */
	public const FAULT_DOCUMENT = 'document';

	/**
	 * @param string|null $fault FAULT_JSON, FAULT_DOCUMENT or null when the document is accepted
	 * @param string|null $faultPath the node of a FAULT_DOCUMENT: '', 'meta.schemaVersion' or 'banners'; null
	 *     otherwise
	 * @param string|null $reason the fault in the words of the journal of the catalog
	 * @param list<mixed> $banners the nodes of the banners in their order, none when there is a fault
	 */
	public function __construct(
		public ?string $fault,
		public ?string $faultPath,
		public ?string $reason,
		public array $banners,
	)
	{
	}
}
