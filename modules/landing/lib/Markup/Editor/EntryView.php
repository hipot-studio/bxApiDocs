<?php

namespace Bitrix\Landing\Markup\Editor;

use Bitrix\Landing\Markup\Delivery\FileLinkSigner;
use Bitrix\Landing\Markup\Delivery\LinkRewriter;
use Bitrix\Landing\Markup\FileStore;
use Bitrix\Landing\Markup\Form\FormEmbedRenderer;
use Bitrix\Landing\Markup\Manifest;
use Bitrix\Landing\Markup\Reference\ReferenceMatcher;

/**
 * The entry document of a package version as the editor (Retouch) sees it, and the way back (ADR 3).
 *
 * Forward: the stored entry gets the static placeholders of the failed image tokens, the signed draft
 * links of the files of the package and the loaders of the CRM forms wrapped into the markers of the
 * editor surface. The cache of LinkRewriter is not used: the editor reads the stored text itself. The
 * links are issued for the expiry given - the term of the carrier block, counted by the adapter
 * (EditorLinkTerm) - or for the editor window of the signer: the editor takes the version of the page
 * from its whole text, so the view of an unchanged page has to stay the same for as long as it may. The
 * links name the user the view is rendered for: the controller serves them only while that user may
 * edit the page.
 *
 * Back: the insertions of the forms go away by the markers, the placeholders give their tokens back and
 * every link of the reverse map of the rewriter becomes the reference it stands for - the first one of a
 * file stored under several paths. A link is recognized as issued, with `&` in its entity forms (the SDK
 * escapes the attributes it sets) and with any `https?://host` before it (the SDK makes root relative
 * urls absolute); the host is not checked. A `./path` reference comes back as the plain path: the
 * rewriter takes both forms, the editor gives one. The links of the uploads of the editor, which are not
 * files of the version yet, are given with their package paths and come back the same way.
 */
final class EntryView
{
	// the action in any spelling the router takes: an alias or a namespace after the module, `\` for a dot.
	// The module stays in the pattern: the entry is free text, `markupFile.get(key)` of its script is no link.
	private const ISSUED_LINK_ACTION_PATTERN = '/landing[.\\\\a-z0-9_]*[.\\\\]markupfile\.get(?![a-z0-9_])/i';
	// the SDK escapes `&` at most twice, an entity or a percent code of a dot is one more level
	private const ISSUED_LINK_DECODE_DEPTH = 3;
	// a browser reads a numeric reference without its semicolon, html_entity_decode() does not
	private const NUMERIC_REFERENCE_PATTERN = '/&#(x[0-9a-f]+|[0-9]+);?/i';
	// a browser drops these characters from a url
	private const URL_IGNORED_CHARACTERS = ["\t", "\r", "\n"];
	// html_entity_decode() leaves the reference of a carriage return as it is
	private const CARRIAGE_RETURN_REFERENCE_PATTERN = '/&#(?:0*13|x0*d);/i';

	private LinkRewriter $rewriter;
	private FormEmbedRenderer $forms;
	private FileLinkSigner $signer;
	private ReferenceMatcher $matcher;

	/** @var \Closure(int): ?string */
	private \Closure $readContent;

	/**
	 * @param FileLinkSigner|null $signer Issuer of the editor expiry; the rewriter signs the links with its own.
	 * @param callable(int): ?string|null $readContent Reader of a stored file by id.
	 */
	public function __construct(
		?LinkRewriter $rewriter = null,
		?FormEmbedRenderer $forms = null,
		?FileLinkSigner $signer = null,
		?ReferenceMatcher $matcher = null,
		?callable $readContent = null,
	)
	{
		$this->signer = $signer ?? new FileLinkSigner();
		$this->rewriter = $rewriter ?? new LinkRewriter($this->signer);
		$this->forms = $forms ?? new FormEmbedRenderer();
		$this->matcher = $matcher ?? new ReferenceMatcher();
		$this->readContent = $readContent
			? \Closure::fromCallable($readContent)
			: static fn(int $fileId): ?string => FileStore::readContent($fileId);
	}

	/**
	 * The entry of the version for the editor; null when the entry cannot be read.
	 * @param int|null $expiresAt Expiry of the draft links; the current editor window by default.
	 * @param int|null $userId The user the view is rendered for, the holder of its links.
	 */
	public function render(Manifest $manifest, int $blockId, ?int $expiresAt = null, ?int $userId = null): ?string
	{
		$entry = ($this->readContent)($manifest->getEntryFileId());
		if ($entry === null)
		{
			return null;
		}

		$entry = $this->matcher->replaceTokens($entry, $this->getPlaceholderByFailedToken($manifest));
		$entry = $this->rewriter->rewrite(
			$entry,
			$manifest,
			$blockId,
			false,
			$expiresAt ?? $this->getExpiresAt(),
			$userId,
		);

		return $this->forms->render($entry, $manifest, false, true);
	}

	/**
	 * The page saved by the editor brought back to the contract form of the entry.
	 * @param int|null $expiresAt Expiry the view was rendered with; the current editor window by default.
	 * @param int|null $userId The user the view was rendered for.
	 * @param array<string, string> $uploadPathByUrl Package path of every upload by its link of the view.
	 */
	public function restore(
		string $html,
		Manifest $manifest,
		int $blockId,
		?int $expiresAt = null,
		?int $userId = null,
		array $uploadPathByUrl = [],
	): string
	{
		$html = FormEmbedRenderer::stripEditorInsertions($html);
		$html = FailedImagePlaceholder::restoreTokens($html);

		$referencesByUrl = $this->rewriter->getReverseMap(
			$manifest,
			$blockId,
			$expiresAt ?? $this->getExpiresAt(),
			$userId,
		);
		foreach ($uploadPathByUrl as $url => $path)
		{
			$referencesByUrl[(string)$url][] = (string)$path;
		}
		$urls = array_keys($referencesByUrl);
		usort($urls, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
		foreach ($urls as $url)
		{
			$reference = $referencesByUrl[$url][0];
			$html = preg_replace_callback(
				$this->buildUrlPattern($url),
				static fn(): string => $reference,
				$html,
			) ?? $html;
		}

		return $html;
	}

	/**
	 * Whether a link of the files of a package is left in the entry, in any case, in any spelling of the
	 * action and in any entity or percent form, with the characters a browser drops from a url inside:
	 * such a link has no reference to come back to. A failed match counts as a link: the save is refused.
	 */
	public static function containsIssuedLink(string $entry): bool
	{
		for ($level = 0; $level <= self::ISSUED_LINK_DECODE_DEPTH; $level++)
		{
			$entry = str_replace(self::URL_IGNORED_CHARACTERS, '', $entry);
			if (preg_match(self::ISSUED_LINK_ACTION_PATTERN, $entry) !== 0)
			{
				return true;
			}

			$terminated = preg_replace(self::NUMERIC_REFERENCE_PATTERN, '&#$1;', $entry) ?? $entry;
			$terminated = preg_replace(self::CARRIAGE_RETURN_REFERENCE_PATTERN, '', $terminated) ?? $terminated;
			$decoded = rawurldecode(html_entity_decode($terminated, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
			if ($decoded === $entry)
			{
				return false;
			}
			$entry = $decoded;
		}

		return false;
	}

	private function getExpiresAt(): int
	{
		return $this->signer->getEditorExpiresAt();
	}

	/**
	 * Placeholder url by the token of every declared image without a file.
	 * @return array<string, string>
	 */
	private function getPlaceholderByFailedToken(Manifest $manifest): array
	{
		$urlByToken = [];
		foreach ($manifest->getImages() as $image)
		{
			$isStored = in_array($image['outcome'], [Manifest::OUTCOME_GENERATED, Manifest::OUTCOME_DOWNLOADED], true);
			if ($isStored || $manifest->findAssetByToken($image['token']) !== null)
			{
				continue;
			}
			$urlByToken[$image['token']] = FailedImagePlaceholder::getUrl($image['token'], (string)($image['aspect'] ?? ''));
		}

		return $urlByToken;
	}

	/**
	 * The link as issued, with any origin before it and `&` in any of its entity forms.
	 */
	private function buildUrlPattern(string $url): string
	{
		$parts = array_map(static fn(string $part): string => preg_quote($part, '#'), explode('&', $url));

		return '#(?:https?://[^/\s"\'()<>]+)?' . implode('&(?:amp;){0,2}', $parts) . '#';
	}
}
