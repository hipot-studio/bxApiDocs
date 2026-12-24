<?php
if (!defined("B_PROLOG_INCLUDED") || B_PROLOG_INCLUDED!==true)die();

use Bitrix\Main\Loader;
use Bitrix\Main\Application;
use Bitrix\Main\Web\Uri;
use Bitrix\Main\Data\Cache;
use Bitrix\Main\LoaderException;
use Bitrix\Main\Localization\Loc;

use Bitrix\ImConnector\Limit;
use Bitrix\ImConnector\Output;
use Bitrix\ImConnector\Result;
use Bitrix\ImConnector\Status;
use Bitrix\ImConnector\Library;
use Bitrix\ImConnector\Connector;
use Bitrix\ImConnector\InfoConnectors;
use Bitrix\ImConnector\Connectors\MaxBusiness;

/**
 * Settings form of the connector "MAX for business". The component owns no state of its own.
 *
 * The feature flag is not checked here. It only filters the displayed lists and the map of
 * components this form is reached through; isConnector() and the gateway know nothing of it.
 */
class ImConnectorMaxBusiness extends \CBitrixComponent
{
	/** Seconds the form waits for the command of the gateway to write the state of the channel. */
	private const STATE_LOCK_WAIT = 3;

	private const FIELD_MAX_USER_ID = 'max_user_id';

	/** Mark of the address the form is reloaded to once the access to the organization is granted. */
	private const PARAM_ACCESS_GRANTED = 'maxbusiness_access_granted';

	/** Mark of the address the template reads a fresh address of granting the access from. */
	private const PARAM_OAUTH_REFRESH = 'maxbusiness_oauth_refresh';

	/** Seconds a snapshot of a channel that has not settled yet is answered from the cache. */
	private const UNSETTLED_SNAPSHOT_TTL = 30;

	/**
	 * Seconds a settled snapshot is answered from the cache. The access of an organization is
	 * revoked on the side of MAX and a subscription runs out there too; neither reaches the portal
	 * on its own in this slice, so the upper bound of the entry is what makes the channel notice.
	 */
	private const SETTLED_SNAPSHOT_TTL = 300;

	/**
	 * The states the administrator cannot leave by anything done in this form: a blocked account and
	 * one that has lost the status of a business account are put right in MAX, and a subscription in
	 * its grace period is paid for there as well. Re-reading those every half a minute would spend a
	 * chain of partner calls on every render of the form and change nothing.
	 *
	 * The rest stay unsettled: a channel with no account, a revoked access and an error are moved by
	 * the administrator right here, and one waiting for MAX is watched live while it waits: a stale
	 * entry there misleads them longer than the chain of calls it saves is worth.
	 */
	private const SETTLED_STATES = [
		MaxBusiness::CONNECTION_STATE_ACTIVE,
		MaxBusiness::CONNECTION_STATE_GRACE_PERIOD,
		MaxBusiness::CONNECTION_STATE_BLOCKED,
		MaxBusiness::CONNECTION_STATE_TERMINATED,
	];

	private string $connector = 'maxbusiness';

	private $cacheId;
	private array $error = [];
	private array $messages = [];

	/** @var Output */
	private $connectorOutput;
	/** @var Status */
	private $status;
	/** @var MaxBusiness */
	private $handler;

	/** Code of the refused operation of this request: it outranks the code of the state read after it. */
	private ?string $operationErrorCode = null;

	/** Behind the read-model of the line stands the gateway, so it is rebuilt once per request. */
	private bool $lineInfoRefreshed = false;

	protected $pageId = 'page_maxbusiness';

	/**
	 * Check the connection of the necessary modules.
	 * @return bool
	 */
	protected function checkModules(): bool
	{
		if (Loader::includeModule('imconnector'))
		{
			return true;
		}

		ShowError(Loc::getMessage('IMCONNECTOR_COMPONENT_MAXBUSINESS_MODULE_NOT_INSTALLED'));

		return false;
	}

	protected function initialization(): void
	{
		$lineId = (int)$this->arParams['LINE'];

		$this->connectorOutput = new Output($this->connector, $lineId);
		$this->status = Status::getInstance($this->connector, $lineId);
		$this->handler = Connector::initConnectorHandler($this->connector);

		$this->arResult['STATUS'] = $this->status->isStatus();
		$this->arResult['ACTIVE_STATUS'] = $this->status->getActive();
		$this->arResult['CONNECTION_STATUS'] = $this->status->getConnection();
		$this->arResult['REGISTER_STATUS'] = $this->status->getRegister();
		$this->arResult['ERROR_STATUS'] = $this->status->getError();
		$this->arResult['IS_SUCCESS_SAVE'] = false;
		$this->arResult['CAN_USE_CONNECTION'] = Limit::canUseConnector($this->connector);
		$this->arResult['INFO_HELPER_LIMIT'] = Limit::getIdInfoHelperConnector($this->connector);

		$this->arResult['CONNECTION_STATE'] = MaxBusiness::CONNECTION_STATE_NOT_CONNECTED;
		$this->arResult['ORG_CONNECTED'] = false;
		$this->arResult['STATE_NOT_READ'] = false;
		$this->arResult['NEEDS_ACCESS_GRANTING'] = $this->needsGrantingTheAccess($this->arResult);
		$this->arResult['ACCOUNTS'] = [];
		$this->arResult['BOUND_ACCOUNT'] = null;
		$this->arResult['OAUTH_START_URL'] = null;
		$this->arResult['OAUTH_TRUSTED_ORIGIN'] = null;
		$this->arResult['ERROR_CODE'] = null;

		$this->cacheId = Connector::getCacheIdConnector($lineId, $this->connector);
	}

	/**
	 * Reset cache of the component and of the info of the line.
	 */
	protected function cleanCache(): void
	{
		Connector::cleanCacheConnector($this->arParams['LINE'], $this->cacheId);
	}

	public function saveForm(): void
	{
		if (!$this->request->isPost() || empty($this->request[$this->connector . '_form']))
		{
			return;
		}

		if (!check_bitrix_sessid())
		{
			$this->error[] = Loc::getMessage('IMCONNECTOR_COMPONENT_MAXBUSINESS_SESSION_HAS_EXPIRED');

			return;
		}

		if ($this->request[$this->connector . '_active'] && empty($this->arResult['ACTIVE_STATUS']))
		{
			// written at once: the state of the line written further in this request brings the status
			// to the row first, and a switch left to the deferred save would be lost, see
			// MaxBusiness::writeActivation()
			$this->handler->writeActivation($this->status);
			$this->arResult['ACTIVE_STATUS'] = $this->status->getActive();

			$this->cleanCache();
		}

		if (empty($this->arResult['ACTIVE_STATUS']))
		{
			return;
		}

		if ($this->request[$this->connector . '_unbind'])
		{
			$this->unbindAccount();
		}
		elseif ($this->request[$this->connector . '_save'])
		{
			$this->bindAccount(trim((string)$this->request[self::FIELD_MAX_USER_ID]));
		}
	}

	public function constructionForm(): void
	{
		global $APPLICATION;

		$this->arResult['NAME'] = Connector::getNameConnectorReal($this->connector);
		$this->arResult['CONNECTOR'] = $this->connector;

		$this->arResult['URL']['INDEX'] = $APPLICATION->GetCurPageParam($this->pageId . '=index', [$this->pageId, 'open_block', 'action']);
		$this->arResult['URL']['DELETE'] = $APPLICATION->GetCurPageParam('', [$this->pageId, 'open_block', 'action']);
		$this->arResult['URL']['SIMPLE_FORM'] = $APPLICATION->GetCurPageParam($this->pageId . '=simple_form', [$this->pageId, 'open_block', 'action']);
		$this->arResult['URL']['SIMPLE_FORM_EDIT'] = $this->arResult['URL']['SIMPLE_FORM'];

		if (empty($this->arResult['ACTIVE_STATUS']))
		{
			return;
		}

		$statusBefore = $this->arResult['STATUS'];
		$snapshot = $this->readSnapshot();

		$isStateRead = empty($snapshot['STATE_NOT_READ']);
		if (!$isStateRead)
		{
			$snapshot = $this->makeSnapshotOfStatus($snapshot['ERROR_CODE'] ?? null);
			$this->error[] = Loc::getMessage('IMCONNECTOR_COMPONENT_MAXBUSINESS_STATE_NOT_READ');
		}

		$this->arResult['STATE_NOT_READ'] = !$isStateRead;
		$this->arResult['ORG_CONNECTED'] = $snapshot['ORG_CONNECTED'];
		$this->arResult['ACCOUNTS'] = $snapshot['ACCOUNTS'];
		$this->arResult['BOUND_ACCOUNT'] = array_key_exists('BOUND_ACCOUNT', $snapshot)
			? $snapshot['BOUND_ACCOUNT']
			: $this->findBoundAccount($snapshot['ACCOUNTS'])
		;
		$this->arResult['CONNECTION_STATE'] = $snapshot['CONNECTION_STATE'];
		$this->arResult['ERROR_CODE'] = $this->operationErrorCode ?? $snapshot['ERROR_CODE'];

		// the revoked access leads to granting it anew, so the address is here in that state as well,
		// and the template is told the answer instead of reaching the same one by the same rule
		$this->arResult['NEEDS_ACCESS_GRANTING'] = $this->needsGrantingTheAccess($snapshot);
		$this->arResult['OAUTH_START_URL'] = $snapshot['OAUTH_START_URL'] ?? null;
		$this->arResult['OAUTH_TRUSTED_ORIGIN'] = $snapshot['OAUTH_TRUSTED_ORIGIN'] ?? null;

		if ($isStateRead)
		{
			$this->applySnapshotState($snapshot);
		}

		$this->arResult['STATUS'] = $this->status->isStatus();
		$this->arResult['CONNECTION_STATUS'] = $this->status->getConnection();
		$this->arResult['REGISTER_STATUS'] = $this->status->getRegister();
		$this->arResult['ERROR_STATUS'] = $this->status->getError();

		// the channel can leave the working state on the side of MAX, and no action of the
		// administrator follows it; the read-model of the line is rebuilt right here when it does
		if ($this->arResult['STATUS'] !== $statusBefore)
		{
			$this->refreshLineInfo();
		}

		$uri = new Uri($this->arResult['URL']['SIMPLE_FORM_EDIT']);
		$uri->addParams(['action' => $this->arResult['BOUND_ACCOUNT'] === null ? 'connect' : 'edit']);
		$this->arResult['URL']['SIMPLE_FORM_EDIT'] = $uri->getUri();

		$uri = new Uri($this->arResult['URL']['SIMPLE_FORM']);
		$uri->addParams([self::PARAM_ACCESS_GRANTED => 'Y', 'sessid' => bitrix_sessid()]);
		$this->arResult['URL']['ACCESS_GRANTED'] = $uri->getUri();

		$uri = new Uri($this->arResult['URL']['SIMPLE_FORM']);
		$uri->addParams([self::PARAM_OAUTH_REFRESH => 'Y', 'sessid' => bitrix_sessid()]);
		$this->arResult['URL']['OAUTH_REFRESH'] = $uri->getUri();
	}

	/**
	 * The command of the gateway writes the state of the channel under the same lock, and every
	 * change moves the revision of the state on: a snapshot read at another revision than the one
	 * stored is older than the state, and is not written over it. Neither is a snapshot applied to
	 * a status this request read before that revision, nor one the gateway gave a lower version than
	 * the one the line holds. What is applied is saved under the lock,
	 * and not left to the deferred save of the end of the request.
	 */
	private function applySnapshotState(array $snapshot): void
	{
		$lockName = MaxBusiness::makeStateLockName((int)$this->arParams['LINE']);
		if (!$this->lockConnectorState($lockName))
		{
			return;
		}

		try
		{
			$revisionRead = $this->handler->readStateRevision($this->status);
			$revision = $this->handler->readStoredStateRevision((int)$this->arParams['LINE']);
			if (($snapshot['STATE_REVISION'] ?? null) !== $revision || $revisionRead !== $revision)
			{
				return;
			}

			// the version of a binding or an unbinding is written past the lock: the snapshot is
			// written only over the row it has been checked against, see MaxBusiness::writeState()
			$this->handler->writeState($this->status, function (Status $status) use ($snapshot, $revision): bool {
				if (
					$this->handler->readStateRevision($status) !== $revision
					|| $this->handler->isGatewayStateOutdated($status, $snapshot['GATEWAY_STATE_VERSION'] ?? null)
				)
				{
					return false;
				}

				$this->handler->applyConnectionState(
					$status,
					[
						'connectionState' => $snapshot['CONNECTION_STATE'],
						'errorCode' => $snapshot['ERROR_CODE'],
					],
					$this->arResult['BOUND_ACCOUNT'],
					$snapshot['GATEWAY_STATE_VERSION'] ?? null
				);

				return true;
			});
		}
		finally
		{
			$this->unlockConnectorState($lockName);
		}
	}

	/**
	 * A form that cannot take the lock leaves the state to the command holding it.
	 */
	protected function lockConnectorState(string $lockName): bool
	{
		if (!Application::getConnection()->lock($lockName, self::STATE_LOCK_WAIT))
		{
			return false;
		}

		// the revision read under the lock must not come off a lagging replica
		Application::getInstance()->getConnectionPool()->useMasterOnly(true);

		return true;
	}

	protected function unlockConnectorState(string $lockName): void
	{
		try
		{
			Application::getConnection()->unlock($lockName);
		}
		finally
		{
			Application::getInstance()->getConnectionPool()->useMasterOnly(false);
		}
	}

	/**
	 * The result of granting the access reaches the window of the form and never the portal itself,
	 * so nothing on the server learns that the snapshot taken before it is already wrong: the form
	 * would show the organization as not connected for another half a minute and offer an address
	 * whose `state` is already spent. The form therefore comes back on an address carrying a mark,
	 * and the mark drops the snapshot: the organization is connected from the very first render.
	 *
	 * The mark is spent at once: the redirect leaves the address without it, so a reload does not
	 * reach the gateway anew, and a mark of a request that is not the administrator's own is
	 * refused by the session check before anything is dropped.
	 */
	protected function consumeAccessGrantedMark(): void
	{
		global $APPLICATION;

		if ($this->request->isPost() || $this->request[self::PARAM_ACCESS_GRANTED] === null)
		{
			return;
		}

		if (check_bitrix_sessid())
		{
			$this->cleanCache();
		}

		LocalRedirect($APPLICATION->GetCurPageParam(
			$this->pageId . '=simple_form',
			[$this->pageId, 'open_block', 'action', self::PARAM_ACCESS_GRANTED, 'sessid']
		));
	}

	/**
	 * The gateway drops the one-time `state` of the authorization as soon as the window has brought
	 * the code back, whether the code was then exchanged or the exchange failed. A refused window
	 * leaves the form standing, so the address the button carries and the one in the snapshot are
	 * both spent, and the next press or a reload within the term of the entry would open a window
	 * MAX answers with an error. The template therefore reads a fresh address from an address
	 * carrying this mark, and the mark drops the snapshot before it is read.
	 *
	 * The page is fetched by the script and never shown, so nothing is redirected; a mark of a
	 * request that is not the administrator's own drops nothing.
	 */
	protected function consumeOauthRefreshMark(): void
	{
		if ($this->request->isPost() || $this->request[self::PARAM_OAUTH_REFRESH] === null)
		{
			return;
		}

		if (check_bitrix_sessid())
		{
			$this->cleanCache();
		}
	}

	/**
	 * @return mixed|void
	 * @throws LoaderException
	 * @throws \Bitrix\Main\ArgumentNullException
	 * @throws \Bitrix\Main\ArgumentOutOfRangeException
	 */
	public function executeComponent()
	{
		$this->includeComponentLang('class.php');

		if (!$this->checkModules())
		{
			return;
		}

		if (!Connector::isConnector($this->connector))
		{
			ShowError(Loc::getMessage('IMCONNECTOR_COMPONENT_MAXBUSINESS_NO_ACTIVE_CONNECTOR'));

			return;
		}

		$this->initialization();
		$this->consumeAccessGrantedMark();
		$this->consumeOauthRefreshMark();

		$this->arResult['PAGE'] = $this->request[$this->pageId];
		$this->saveForm();
		$this->constructionForm();

		if (!empty($this->error))
		{
			$this->arResult['error'] = $this->error;
		}

		if (!empty($this->messages))
		{
			$this->arResult['messages'] = $this->messages;
		}

		$this->includeComponentTemplate();
	}

	/**
	 * The account taken by another line is refused by the gateway, and the name of that line reaches
	 * the form through `boundLineTitle` of the accounts re-read right after.
	 */
	private function bindAccount(string $maxUserId): void
	{
		if ($maxUserId === '')
		{
			// nothing is chosen on the first entry, and the gateway answers a code the administrator
			// has no way to read: the form says what to do instead of spending a call on it
			$this->error[] = Loc::getMessage('IMCONNECTOR_COMPONENT_MAXBUSINESS_NO_ACCOUNT_CHOSEN');

			return;
		}

		$answer = $this->callConnector('bindBusinessAccount', [['maxUserId' => $maxUserId]]);

		if ($answer->isSuccess())
		{
			$this->recordGatewayStateVersion($answer);
			$this->messages[] = Loc::getMessage('IMCONNECTOR_COMPONENT_MAXBUSINESS_OK_SAVE');
			$this->arResult['IS_SUCCESS_SAVE'] = true;
		}
		else
		{
			$this->operationErrorCode = $this->readErrorCode($answer);
			$this->error[] = Loc::getMessage('IMCONNECTOR_COMPONENT_MAXBUSINESS_NO_SAVE');
		}

		$this->afterChange();
	}

	/**
	 * The access to the organization stays, so the line is connected again without granting it anew.
	 */
	private function unbindAccount(): void
	{
		$answer = $this->callConnector('unbindBusinessAccount');

		if ($answer->isSuccess())
		{
			$this->recordGatewayUnbinding($answer);
			$this->messages[] = Loc::getMessage('IMCONNECTOR_COMPONENT_MAXBUSINESS_OK_UNBIND');
		}
		else
		{
			$this->operationErrorCode = $this->readErrorCode($answer);
			$this->error[] = Loc::getMessage('IMCONNECTOR_COMPONENT_MAXBUSINESS_NO_UNBIND');
		}

		$this->afterChange();
	}

	/**
	 * The gateway answers a binding and an unbinding with the version of the state of the line it
	 * has made, and a command of the state it queued before may arrive at any moment after: the
	 * version is written at once, so that command finds it and is dropped. The write takes no lock
	 * of the state and so never waits behind a command holding it: it is a conditional update of
	 * the row that only moves the version on, see MaxBusiness::recordGatewayStateVersion(). A
	 * gateway of an earlier slice answers no version, and nothing is written.
	 */
	private function recordGatewayStateVersion(Result $answer): void
	{
		$version = MaxBusiness::parseGatewayStateVersion($answer->getResult());
		if ($version === null)
		{
			return;
		}

		$this->handler->recordGatewayStateVersion($this->status, $version);
	}

	/**
	 * The successful unbinding leaves the line empty in the same conditional write as its version:
	 * the snapshot read right after may be skipped behind the lock or for an unreadable answer, and
	 * the gateway sends no command of the state for it, see MaxBusiness::recordGatewayUnbinding().
	 */
	private function recordGatewayUnbinding(Result $answer): void
	{
		$version = MaxBusiness::parseGatewayStateVersion($answer->getResult());
		if ($version === null)
		{
			return;
		}

		$this->handler->recordGatewayUnbinding($this->status, $version);
	}

	private function afterChange(): void
	{
		$this->cleanCache();
		$this->refreshLineInfo();
	}

	protected function refreshLineInfo(): void
	{
		if ($this->lineInfoRefreshed)
		{
			return;
		}

		$this->lineInfoRefreshed = true;
		InfoConnectors::refreshInfoConnectors((int)$this->arParams['LINE']);
	}

	/**
	 * The address of granting the access and the origin the template accepts the result from, read
	 * together with the accounts: a channel with no organization behind it would otherwise reach
	 * the gateway twice on every render. A refused command leaves both empty, and the form says so
	 * instead of showing a dead button.
	 *
	 * @return array
	 */
	private function readOauthStart(): array
	{
		$origin = $this->readPortalOrigin();
		$answer = $this->callConnector('getOauthUrl', [['returnOrigin' => $origin]]);
		$oauth = is_array($answer->getResult()) ? $answer->getResult() : [];

		$startUrl = $this->readWebAddress((string)($oauth['authorization_url'] ?? ''));
		$trustedOrigin = $this->readWebOrigin((string)($oauth['callback_origin'] ?? ''));

		// the window is opened for one source and its result is accepted from that source alone, so
		// half of the pair is not an address to offer: the button would open a window nothing reads
		$addressed = $startUrl !== null && $trustedOrigin !== null;

		return [
			'OAUTH_RETURN_ORIGIN' => $origin,
			'OAUTH_START_URL' => $addressed ? $startUrl : null,
			'OAUTH_TRUSTED_ORIGIN' => $addressed ? $trustedOrigin : null,
		];
	}

	/**
	 * The address reaches `window.open` as it is, so a scheme the browser runs as code would put the
	 * answer of the gateway into the origin of the portal, with the session of the administrator who
	 * pressed the button: `javascript:`, `data:` and their kin stay out by the list of the two
	 * schemes a page is fetched over, the same list `Connector::validateUrl()` keeps. Which of the
	 * two is served is the business of the gateway, not of the form that opens what it answered.
	 *
	 * The address is answered as it came: the path and the one-time `state` of the authorization
	 * live in it, and a rebuilt address would be an address of another window.
	 *
	 * @param string $address Address as the gateway reported it.
	 *
	 * @return string|null
	 */
	private function readWebAddress(string $address): ?string
	{
		return $this->isWebAddress(new Uri($address)) ? $address : null;
	}

	/**
	 * The origin the template accepts the result of the authorization from is compared to
	 * `event.origin` character by character, and the browser reports that one in a single form: the
	 * scheme and the host in lower case, no port when it is the one of the scheme, and nothing of
	 * the path. The setting of the portal the gateway builds this value from carries none of that,
	 * so a trailing slash or a spelled out `:443` would silently drop the result of a window the
	 * administrator has already gone through.
	 *
	 * @param string $address Address as the gateway reported it.
	 *
	 * @return string|null
	 */
	private function readWebOrigin(string $address): ?string
	{
		$uri = new Uri($address);

		if (!$this->isWebAddress($uri))
		{
			return null;
		}

		// a port left out is answered as the one of the scheme, so the two cases meet here
		$port = $uri->getPort();
		$defaultPort = $uri->getScheme() === 'https' ? 443 : 80;

		return $uri->getScheme() . '://' . $uri->getHost() . ($port === $defaultPort ? '' : ':' . $port);
	}

	private function isWebAddress(Uri $uri): bool
	{
		return $uri->getHost() !== '' && in_array($uri->getScheme(), ['http', 'https'], true);
	}

	/**
	 * The gateway posts the result of the authorization to this origin and to no other, so it is
	 * what the address of granting the access is asked for and what an entry of the cache holding
	 * that address stays good for.
	 *
	 * @return string
	 */
	private function readPortalOrigin(): string
	{
		// The address of the portal as the portal itself is configured, never the `Host` of the
		// request: this origin travels to the gateway and the result of the authorization is posted
		// to it, so a header a client can set would be a client choosing that addressee.
		return Library::getCurrentServerUrl();
	}

	/**
	 * A settled channel is re-read rarely and an unsettled one often, but neither on every request:
	 * behind the snapshot stands a chain of partner calls. Both live in one entry, and the moment
	 * of the read kept inside it is what either term is measured against.
	 */
	private function readSnapshot(): array
	{
		$cache = Cache::createInstance();

		if ($cache->initCache(Library::CACHE_TIME_COMPONENT, $this->cacheId, Library::CACHE_DIR_COMPONENT))
		{
			$cached = $cache->getVars();
			if (is_array($cached) && $this->isSnapshotStillGood($cached))
			{
				return $cached;
			}

			// the entry is there and initCache would hand it back again
			$cache->forceRewriting(true);
		}

		// the revision the status had before the gateway was asked: whatever moves it meanwhile is
		// newer than the answer
		$revision = $this->handler->readStateRevision($this->status);

		if (!$cache->startDataCache())
		{
			return $this->readAccounts() + ['STATE_REVISION' => $revision];
		}

		$snapshot = $this->readAccounts() + ['STATE_REVISION' => $revision];
		if (!empty($snapshot['STATE_NOT_READ']))
		{
			$cache->abortDataCache();

			return $snapshot;
		}

		$snapshot += ['READ_AT' => time()];
		$cache->endDataCache($snapshot);

		return $snapshot;
	}

	/**
	 * The gateway has not told the state of the channel, so the form shows the one the channel
	 * already carries and leaves the status as it is.
	 */
	private function makeSnapshotOfStatus(?string $errorCode): array
	{
		$state = $this->handler->readConnectionState($this->status);
		if ($state === '')
		{
			$state = MaxBusiness::CONNECTION_STATE_ERROR;
		}

		$data = $this->status->getData();
		$boundAccount = is_array($data[MaxBusiness::DATA_ACCOUNT] ?? null) ? $data[MaxBusiness::DATA_ACCOUNT] : null;

		return [
			'ORG_CONNECTED' => !in_array(
				$state,
				[MaxBusiness::CONNECTION_STATE_NOT_CONNECTED, MaxBusiness::CONNECTION_STATE_ACCESS_REVOKED],
				true
			),
			'ACCOUNTS' => [],
			'BOUND_ACCOUNT' => $boundAccount,
			'CONNECTION_STATE' => $state,
			'ERROR_CODE' => $errorCode,
		];
	}

	/**
	 * A refused or half-finished connection is cached too, which keeps the form from asking MAX on
	 * every request, but only for as long as the administrator would not notice. A settled one is
	 * bounded as well, just far more loosely: it is the only thing that ever ends it.
	 */
	private function isSnapshotStillGood(array $snapshot): bool
	{
		if (!isset($snapshot['CONNECTION_STATE']))
		{
			return false;
		}

		// the address of granting the access is issued for one origin of the portal, and the result
		// of the authorization is posted to that origin alone
		if (
			$this->needsGrantingTheAccess($snapshot)
			&& (string)($snapshot['OAUTH_RETURN_ORIGIN'] ?? '') !== $this->readPortalOrigin()
		)
		{
			return false;
		}

		$ttl = in_array($snapshot['CONNECTION_STATE'], self::SETTLED_STATES, true)
			? self::SETTLED_SNAPSHOT_TTL
			: self::UNSETTLED_SNAPSHOT_TTL
		;

		return (int)($snapshot['READ_AT'] ?? 0) + $ttl > time();
	}

	private function readAccounts(): array
	{
		$answer = $this->callConnector('getBusinessAccounts');

		if (!$this->handler->isChannelStateReported($answer))
		{
			return [
				'STATE_NOT_READ' => true,
				'ERROR_CODE' => $this->readErrorCode($answer) ?? MaxBusiness::ERROR_STATE_NOT_RESOLVED,
			];
		}

		$payload = is_array($answer->getResult()) ? $answer->getResult() : [];
		$accounts = $this->addLineTitles(is_array($payload['accounts'] ?? null) ? $payload['accounts'] : []);

		$state = $this->handler->resolveConnectionState(
			$answer,
			(string)($payload['org']['state'] ?? ''),
			$this->findBoundAccount($accounts)
		);

		$snapshot = [
			'ORG_CONNECTED' => $answer->isSuccess(),
			'ACCOUNTS' => $accounts,
			'CONNECTION_STATE' => $state['connectionState'],
			'ERROR_CODE' => $this->escapeExternalText((string)$state['errorCode']) ?: null,
			'GATEWAY_STATE_VERSION' => MaxBusiness::parseGatewayStateVersion($payload),
		];

		return $this->needsGrantingTheAccess($snapshot) ? $snapshot + $this->readOauthStart() : $snapshot;
	}

	/**
	 * A refused call leaves the access unknown, and a revoked one leads to granting it anew rather
	 * than to the support: the form has one action in it and no state may leave it without that
	 * action. A successful read of a revoked organization says so by the state of the channel alone.
	 *
	 * The answer reaches the template as `NEEDS_ACCESS_GRANTING` and is nowhere written a second
	 * time: a rule kept in two places parts in two the day a state is added to it.
	 *
	 * @param array $channel State of the channel: a snapshot of it or the data of the template.
	 *
	 * @return bool
	 */
	private function needsGrantingTheAccess(array $channel): bool
	{
		return empty($channel['ORG_CONNECTED'])
			|| ($channel['CONNECTION_STATE'] ?? '') === MaxBusiness::CONNECTION_STATE_ACCESS_REVOKED
		;
	}

	/**
	 * The connector handler owns the encoding of a snapshot for every boundary it enters the portal
	 * by, and this form is one of them: the fields it covers are `MaxBusiness::ACCOUNT_PRINTED_FIELDS`
	 * and the component only delegates to it. A list kept here as well would part from that one.
	 *
	 * The state of an account and the line it holds are left alone: those are read by the code and
	 * not printed as they are.
	 *
	 * @param array $account Snapshot of an account as the gateway reported it.
	 *
	 * @return array
	 */
	private function escapeAccount(array $account): array
	{
		return $this->handler->escapeAccount($account);
	}

	private function escapeExternalText(string $text): string
	{
		return htmlspecialcharsbx($text);
	}

	/**
	 * The gateway keeps no names of lines, so the names of the lines holding the accounts are read here.
	 * A name that is gone stays empty and the template shows a fallback text instead of an id.
	 */
	private function addLineTitles(array $accounts): array
	{
		$boundLineIds = [];
		foreach ($accounts as $account)
		{
			$boundLineId = (int)($account['boundLineId'] ?? 0);
			if ($boundLineId > 0)
			{
				$boundLineIds[$boundLineId] = $boundLineId;
			}
		}

		$titles = empty($boundLineIds) ? [] : $this->readLineTitles(array_values($boundLineIds));

		foreach ($accounts as $index => $account)
		{
			$boundLineId = (int)($account['boundLineId'] ?? 0);

			$account['boundLineId'] = $boundLineId > 0 ? $boundLineId : null;
			$account['boundLineTitle'] = $boundLineId > 0 ? (string)($titles[$boundLineId] ?? '') : '';

			$accounts[$index] = $this->escapeAccount($account);
		}

		return $accounts;
	}

	/**
	 * @param int[] $lineIds Lines of Open Lines.
	 *
	 * @return array<int, string> Names of the lines that exist, by line id.
	 */
	protected function readLineTitles(array $lineIds): array
	{
		$lineIds = array_values(array_filter(array_map('intval', $lineIds), static fn(int $id): bool => $id > 0));
		if (empty($lineIds) || !Loader::includeModule('imopenlines'))
		{
			return [];
		}

		$titles = [];
		$rows = \Bitrix\ImOpenLines\Model\ConfigTable::getList([
			'select' => ['ID', 'LINE_NAME'],
			'filter' => ['@ID' => $lineIds],
		]);
		while ($row = $rows->fetch())
		{
			$titles[(int)$row['ID']] = (string)$row['LINE_NAME'];
		}

		return $titles;
	}

	private function findBoundAccount(array $accounts): ?array
	{
		$lineId = (int)$this->arParams['LINE'];

		foreach ($accounts as $account)
		{
			if ((int)($account['boundLineId'] ?? 0) === $lineId && $lineId > 0)
			{
				return $account;
			}
		}

		return null;
	}

	private function readErrorCode(Result $answer): ?string
	{
		foreach ($answer->getErrors() as $error)
		{
			$code = (string)$error->getCode();
			if ($code !== '')
			{
				return $this->escapeExternalText($code);
			}
		}

		return null;
	}

	/**
	 * The single point the outgoing commands of the gateway go through.
	 */
	protected function callConnector(string $command, array $arguments = []): Result
	{
		return call_user_func_array([$this->connectorOutput, $command], $arguments);
	}
};
