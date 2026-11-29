<?php

namespace Bitrix\Sign\Ui\Protocol;

use Bitrix\Main\Web\Uri;

/**
 * The one way the signing protocol is opened from. Every surface that offers it - the safe of the company, the
 * grids of documents, the kanban, the timeline - opens the same page the same way, so a surface that changes
 * how the protocol is shown does not have to be found and fixed in four places.
 */
class ProtocolEntryPoint
{
	private const PRINT_PAGE = '/bitrix/components/bitrix/sign.b2e.protocol.print/print.php';

	/** The side panel is wide enough for the row of a member with the requisites of their signature. */
	private const PANEL_WIDTH = 850;

	public static function getPrintUrl(int $documentId, string $siteId): string
	{
		return (new Uri(self::PRINT_PAGE))
			// the entrypoint stands on its own and reads the site from the query: without it a portal
			// whose sites share the domain would print the protocol in the culture of the default site
			->addParams([
				'documentId' => $documentId,
				'site_id' => $siteId,
			])
			->getUri()
		;
	}

	/**
	 * The protocol opens in a side panel of its own instead of following a link: a surface that lives inside a
	 * panel itself would otherwise navigate that panel away from itself, and the panel is reopened by url - the
	 * next visit would show the protocol instead of the surface. A panel also gives the page a loader of its
	 * own, and the page is built from the members of the document, long enough for a blank frame to read as a
	 * broken screen.
	 */
	public static function getOpenSliderScript(string $printUrl): string
	{
		$url = \CUtil::JSEscape($printUrl);

		// the protocol of a living process changes, so the panel is not restored from the cache
		return "BX.SidePanel.Instance.open('{$url}', {width: " . self::PANEL_WIDTH . ', cacheable: false});';
	}
}
