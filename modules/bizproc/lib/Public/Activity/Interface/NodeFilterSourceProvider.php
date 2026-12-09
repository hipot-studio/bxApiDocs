<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Activity\Interface;

interface NodeFilterSourceProvider
{
	/**
	 * @return array{title: string, documentType: array, fields: array}|null null when the source
	 *     is not applicable to the given context.
	 */
	public function getMetadata(array $contextDocumentType): ?array;

	/**
	 * @return array<int, array> Document identifiers, the freshest one first.
	 */
	public function resolveDocumentIds(array $conditions, array $rootDocumentId, int $limit): array;
}
