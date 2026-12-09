<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Api\Response\TemplateFragmentService;

/**
 * A stock fragment ready to be put on the canvas: the answer of a fragment of the library plus what only a
 * stock fragment brings - the fields its wizards declare, and the places to review that depend on the scheme
 * the fragment lands on, which only the editor sees after the insertion.
 *
 * An entry of the list to review may carry the code of a hint of the package
 * ({@see \Bitrix\Bizproc\Workflow\Template\Fragment\Stock\StockFragmentCatalog::HINT_BOT_NOT_CONFIGURED});
 * the phrase belongs to the editor.
 */
final class PrepareStockInsertResponse extends PrepareInsertResponse
{
	/**
	 * @return array<string, array> the declarations of the fields of the kept wizards, by the key of a field,
	 *         in the form the editor writes the constants of a template in
	 */
	public function getConstants(): array
	{
		return $this->data['constants'] ?? [];
	}

	/**
	 * @param array<string, array> $constants
	 */
	public function setConstants(array $constants): static
	{
		$this->data['constants'] = $constants;

		return $this;
	}

	/**
	 * @return list<array{nodeName: string, title: string, nodeType: string, hint: string}> the places to
	 *         review when the scheme, after the insertion, has no node of the type
	 */
	public function getReviewIfMissing(): array
	{
		return $this->data['reviewIfMissing'] ?? [];
	}

	/**
	 * @param list<array{nodeName: string, title: string, nodeType: string, hint: string}> $reviewIfMissing
	 */
	public function setReviewIfMissing(array $reviewIfMissing): static
	{
		$this->data['reviewIfMissing'] = $reviewIfMissing;

		return $this;
	}
}
