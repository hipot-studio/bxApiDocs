<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Activity\Interface;

use Bitrix\Bizproc\Public\Entity\Document\DocumentComplexType;

interface DocumentFieldsPropertyProvider
{
	/** @return array<string, DocumentComplexType> */
	public static function getDocumentFieldsProperties(DocumentComplexType $targetDocumentType): array;
}
