<?php

namespace Bitrix\Landing\Subtype;

use Bitrix\Landing\Block;
use Bitrix\Main\Web\Json;

/**
 * Block with untrusted custom code.
 *
 * The source is stored in the block row and is never printed into the portal document as markup:
 * the server prints an escaped JSON payload next to an empty mount point, the client extension
 * hands the source to a sandboxed frame with an opaque origin.
 */
class CustomCode
{
	public const SUBTYPE_CODE = 'customcode';
	public const EXTENSION_NAME = 'landing.customcode';

	/**
	 * Version of the payload format, read by the client extension.
	 */
	public const PAYLOAD_VERSION = 1;

	public const MODE_BLOCK = 'block';
	public const MODE_FULLPAGE = 'fullpage';

	/**
	 * Mount mode of a carrier given to another editor: the container has no payload, landing.customcode skips it.
	 */
	public const MOUNT_MODE_EXTERNAL = 'external';

	private const WRAPPER_CLASS = 'landing-custom-code';
	private const MOUNT_CLASS = 'landing-custom-code__mount';
	private const BLOCK_ATTRIBUTE = 'data-custom-code-block';
	private const SOURCE_ATTRIBUTE = 'data-custom-code-source';
	private const MOUNT_MODE_ATTRIBUTE = 'data-custom-code-mode';

	/**
	 * Blocks of the current hit whose source is mounted by another editor.
	 * @var array<int, true>
	 */
	private static array $externalBlocks = [];

	/**
	 * Prepare manifest.
	 * @param array $manifest Block's manifest.
	 * @param Block|null $block Block instance.
	 * @param array $params Additional params.
	 * @return array
	 */
	public static function prepareManifest(array $manifest, ?Block $block = null, array $params = []): array
	{
		// there is nothing to edit by nodes: the whole block is the source
		$manifest['nodes'] = [];
		$manifest['cards'] = [];
		$manifest['attrs'] = [];
		$manifest['style'] = [
			'block' => [],
			'nodes' => [],
		];

		// in edit mode a repo block gets no own assets.js, so the mounter comes as an extension
		$manifest['assets'] = [
			'ext' => [self::EXTENSION_NAME],
		];

		$manifest['block']['subtype_params']['mode'] = self::getMode($params);

		return $manifest;
	}

	/**
	 * Checks whether the manifest declares the custom code subtype.
	 * @param array $manifest Block's manifest.
	 * @return bool
	 */
	public static function isCustomCode(array $manifest): bool
	{
		$subtypes = (array)($manifest['block']['subtype'] ?? []);
		$subtypes = array_map('mb_strtolower', array_filter($subtypes, 'is_string'));

		return in_array(self::SUBTYPE_CODE, $subtypes, true);
	}

	/**
	 * Returns the block wrapper: a container, the source as a JSON payload and a mount point.
	 * The frame itself is created by the client, the source never becomes markup of this document.
	 * A block given to another editor (setExternalMount) gets no payload, its container is marked instead.
	 * @param int $blockId Block id.
	 * @param string $source Raw source of the block.
	 * @param array $manifest Block's manifest.
	 * @return string
	 */
	public static function getWrapper(int $blockId, string $source, array $manifest): string
	{
		if (isset(self::$externalBlocks[$blockId]))
		{
			return '<div class="' . self::WRAPPER_CLASS . '" ' . self::BLOCK_ATTRIBUTE . '="' . $blockId . '" '
				. self::MOUNT_MODE_ATTRIBUTE . '="' . self::MOUNT_MODE_EXTERNAL . '">'
				. '<div class="' . self::MOUNT_CLASS . '"></div>'
				. '</div>';
		}

		$payload = Json::encode([
			'source' => $source,
			'mode' => self::getMode($manifest['block']['subtype_params'] ?? []),
			'version' => self::PAYLOAD_VERSION,
		]);

		return '<div class="' . self::WRAPPER_CLASS . '" ' . self::BLOCK_ATTRIBUTE . '="' . $blockId . '">'
			. '<script type="application/json" ' . self::SOURCE_ATTRIBUTE . '>' . $payload . '</script>'
			. '<div class="' . self::MOUNT_CLASS . '"></div>'
			. '</div>';
	}

	/**
	 * Gives the block to another editor for the current hit, or takes it back: the wrapper of such a block
	 * is printed without the payload, and the editor reads the source by its own channel.
	 * @param int $blockId Block id.
	 * @param bool $external Whether the block is mounted by another editor.
	 * @return void
	 */
	public static function setExternalMount(int $blockId, bool $external = true): void
	{
		if ($external)
		{
			self::$externalBlocks[$blockId] = true;
		}
		else
		{
			unset(self::$externalBlocks[$blockId]);
		}
	}

	/**
	 * Checks whether the block is mounted by another editor in the current hit.
	 * @param int $blockId Block id.
	 * @return bool
	 */
	public static function isExternalMount(int $blockId): bool
	{
		return isset(self::$externalBlocks[$blockId]);
	}

	private static function getMode(array $params): string
	{
		$mode = $params['mode'] ?? null;

		return $mode === self::MODE_FULLPAGE ? self::MODE_FULLPAGE : self::MODE_BLOCK;
	}
}
