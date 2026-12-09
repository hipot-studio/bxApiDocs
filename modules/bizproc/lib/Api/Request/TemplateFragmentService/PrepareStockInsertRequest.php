<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Api\Request\TemplateFragmentService;

/**
 * The preparation of an insertion of a stock fragment. The fragment is named by the code of its package, and
 * everything it is judged by belongs to the RECIPIENT, as for a fragment of the library - except the published
 * baseline: the only storage a stock fragment is trusted with is the one its own copy creates.
 */
final class PrepareStockInsertRequest
{
	/**
	 * @param string $code the code of the package
	 *        ({@see \Bitrix\Bizproc\Workflow\Template\Fragment\Stock\StockFragmentCatalog::CODE_PATTERN})
	 * @param string $languageId the language of the user, the phrases of the package are put in it
	 * @param array $targetDocumentType the triple of the document type of the recipient
	 * @param bool $complexNodeConnectionsAvailable the rollout verdict of the editor: without the connections of
	 *        the complex nodes a tool of an AI agent has nothing to be attached by and is left out
	 */
	public function __construct(
		public readonly string $code,
		public readonly int $userId,
		public readonly string $languageId,
		public readonly array $targetDocumentType,
		public readonly bool $complexNodeConnectionsAvailable = false,
	)
	{}
}
