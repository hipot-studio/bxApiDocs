<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\DataProviders\History\BbCode;

use Bitrix\AiAssistant\Core\Im\ImBot;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Entity\User\User;
use Bitrix\Im\V2\Entity\User\UserFactory;
use Bitrix\Imbot\Bot\CopilotChatBot;
use Bitrix\Main\Loader;

/**
 * Turns the id inside an id-bearing bb-code into the signature the agent is allowed to read.
 *
 * The body of a tag is authored by whoever wrote the message and can claim any identity, so the
 * rendered signature always comes from the record instead. A tag whose id nobody occupies has no
 * signature and degrades to its plain body.
 *
 * A chat title is disclosed only when the message's author could read it too: the id in a [CHAT]
 * tag is the sender's claim, so an author outside that chat vouches for nothing.
 *
 * One instance serves one context (one history build): it carries the resolved decisions and the
 * budget that bounds how many of them a single agent run pays for.
 */
class SignatureResolver
{
	public const SOURCE_USER = 'user';
	public const SOURCE_CHAT = 'chat';

	private const SIGNATURE_MAX_LENGTH = 100;

	/**
	 * How many ids one context may resolve, shared by every source; each id past that degrades to a
	 * flat body. The sender alone decides how many tags the history carries, while every id costs
	 * the viewer's access check on the messenger's side (~3.5 queries per chat; users come in one
	 * query per batch). Live data: at most 12 distinct ids in a message and 22 across a
	 * 1000-message chat window. Users and chats share this one budget, so the ceiling per source
	 * stays the measured 25.
	 */
	private const MAX_RESOLVED_IDS = 50;

	/** @var array<string, string|null> "<source>:<id>" => signature; null = no signature to show. */
	private array $cache = [];

	private int $viewerUserId;

	/** Ids the batch loader saw as bots, remembered so rendersLegacyName() reads nothing again. */
	private array $botIds = [];

	/** Memo of viewer(): false until the single read of the viewer record has happened. */
	private User|false|null $viewer = false;

	/** @var array<string, bool> "<chat id>:<author id>" => may that author reference that chat. */
	private array $vouched = [];

	/** @var array<int, bool> Memo of the registered sender check per author. */
	private array $trustedBotAuthors = [];

	/**
	 * @param int $viewerUserId Whoever the context is built for. A chat title is written by whoever
	 * renamed the chat rather than by the sender quoting it, so it is readable only inside the chats
	 * this viewer belongs to; without a viewer no chat resolves at all.
	 */
	public function __construct(int $viewerUserId = 0)
	{
		$this->viewerUserId = $viewerUserId;
	}

	/**
	 * @param string $source One of the SOURCE_* constants.
	 * @param int $authorId Whoever wrote the message the tag was found in. The default vouches for
	 * nothing: an unknown author is not authority to read anything.
	 * @return string|null Signature to render inside the tag, or null when the tag must degrade.
	 */
	public function resolve(string $source, int $id, int $authorId = 0): ?string
	{
		$key = $source . ':' . $id;
		if (!array_key_exists($key, $this->cache))
		{
			$this->resolveBatch($source, [$id]);
		}

		// Past the budget the id stays undecided and its tag degrades to its plain body.
		$signature = $this->cache[$key] ?? null;

		return $signature !== null && $this->authorMayReference($source, $id, $authorId) ? $signature : null;
	}

	/**
	 * A signature the viewer may read still needs the author to vouch for the id behind it: without
	 * that, sending the id of a chat to somebody who is in it reads its title back out of the agent.
	 *
	 * A test double overrides it to reach the signature branches without a stand's chats and users.
	 */
	protected function authorMayReference(string $source, int $id, int $authorId): bool
	{
		// User tags are already filtered by the author's access when the message is written, in
		// \Bitrix\Im\Text::filterUserBbCodes(); chats have no such filter.
		if ($source !== self::SOURCE_CHAT || $authorId === $this->viewerUserId)
		{
			return true;
		}

		if ($authorId <= 0)
		{
			return false;
		}

		$key = $id . ':' . $authorId;
		if (!array_key_exists($key, $this->vouched))
		{
			// Counted apart from the signatures: one chat quoted by many authors costs a check per
			// author, and the senders alone decide how many of them a history carries.
			if (count($this->vouched) >= self::MAX_RESOLVED_IDS)
			{
				return false;
			}

			$this->vouched[$key] = $this->isTrustedBotAuthor($authorId)
				|| Chat::getInstance($id)->checkAccess($authorId)->isSuccess()
			;
		}

		return $this->vouched[$key];
	}

	/**
	 * Only our own senders may vouch without membership. An external bot must not use the viewer's
	 * access to disclose a private title its operator cannot read.
	 */
	private function isTrustedBotAuthor(int $authorId): bool
	{
		return $this->trustedBotAuthors[$authorId] ??= Loader::includeModule('imbot')
			&& ($authorId === ImBot::getBotId() || $authorId === CopilotChatBot::getBotId());
	}

	/**
	 * Decide a batch of ids at once and cache every outcome, absence included — a loader does not
	 * remember a missing row, so an unknown id would otherwise be queried again on every occurrence.
	 * Users arrive in one query for the whole batch; who may read each of them, and every chat, is
	 * asked for per id, since only the messenger can say.
	 *
	 * @param int[] $ids
	 */
	public function resolveBatch(string $source, array $ids): void
	{
		$pending = [];
		foreach ($ids as $id)
		{
			if ($id > 0 && !array_key_exists($source . ':' . $id, $this->cache))
			{
				$pending[$id] = true;
			}
		}

		$budget = self::MAX_RESOLVED_IDS - count($this->cache);
		if ($pending === [] || $budget <= 0)
		{
			return;
		}

		$pending = array_slice(array_keys($pending), 0, $budget);
		$signatures = $this->loadSignatures($source, $pending);

		foreach ($pending as $id)
		{
			$this->cache[$source . ':' . $id] = $signatures[$id] ?? null;
		}
	}

	/**
	 * The short form "[USER=5][/USER]" is rendered by the stripper as the target's full name with no
	 * viewer asked, so it may stay only for a bot: its name is nobody's secret, and the agent
	 * addressed that way must still see whom the sender meant.
	 *
	 * The flag comes from the batch that already refused this id, so the answer costs no read of its
	 * own; an id this context never loaded — past the budget, or unknown — renders no name.
	 */
	public function rendersLegacyName(string $source, int $id): bool
	{
		return $source === self::SOURCE_USER && isset($this->botIds[$id]);
	}

	/** How many more decisions this context can pay for. */
	public function remainingBudget(): int
	{
		return max(0, self::MAX_RESOLVED_IDS - count($this->cache));
	}

	/** A decided id costs nothing to render again, so a warm-up must not spend a slot on it. */
	public function isResolved(string $source, int $id): bool
	{
		return array_key_exists($source . ':' . $id, $this->cache);
	}

	/**
	 * The one place an id turns into a rendered signature; a test double overrides it to reach the
	 * refusal and budget branches without depending on the records a particular stand happens to have.
	 *
	 * @param int[] $ids
	 * @return array<int, string|null>
	 */
	protected function loadSignatures(string $source, array $ids): array
	{
		return $source === self::SOURCE_CHAT ? $this->loadChatTitles($ids) : $this->loadUserNames($ids);
	}

	/**
	 * Who may see whom is asymmetric, so the messenger is asked from the viewer's side; the order of
	 * the checks is taken from \Bitrix\Im\Text::filterUserBbCodes(). Without a viewer nobody
	 * resolves, the same refusal a chat gets — an id that reaches here on behalf of nobody would
	 * otherwise render the name of a colleague its sender cannot see; a viewer that does not exist
	 * or is deactivated is nobody too.
	 *
	 * @param int[] $ids
	 * @return array<int, string|null>
	 */
	private function loadUserNames(array $ids): array
	{
		$names = [];
		$viewer = $this->viewer();
		if ($viewer === null)
		{
			foreach ($ids as $id)
			{
				$names[$id] = null;
			}

			return $names;
		}

		foreach (self::loadUsers($ids) as $id => $user)
		{
			// Remembered for rendersLegacyName(): the short form of a bot tag survives the stripper.
			if ($user->isBot())
			{
				$this->botIds[$id] = true;
			}

			// A bot mention names the agent itself or another bot: an id there would let it address
			// one. Inactive and unknown ids have nothing to render either.
			if (!$user->isExist() || !$user->isActive() || $user->isBot())
			{
				$names[$id] = null;

				continue;
			}

			if (!$viewer->checkAccess($id)->isSuccess())
			{
				$names[$id] = null;

				continue;
			}

			$name = self::sanitize((string)$user->getName());
			$names[$id] = $name === '' ? null : $name;
		}

		return $names;
	}

	/**
	 * The batch loader arrived in im 26.1000.0, while this module still ships against im 26.900.0.
	 * Drop this branch, and loadUsersOneByOne() with it, once the module depends on im 26.1000.0.
	 *
	 * @param int[] $ids
	 * @return array<int, User>
	 */
	private static function loadUsers(array $ids): array
	{
		$factory = UserFactory::getInstance();

		return method_exists($factory, 'getUsersByIds')
			? $factory->getUsersByIds($ids)
			: self::loadUsersOneByOne($ids);
	}

	/**
	 * Costs a query per id where the batch takes one, so it stays bounded by MAX_RESOLVED_IDS.
	 *
	 * @param int[] $ids
	 * @return array<int, User>
	 */
	private static function loadUsersOneByOne(array $ids): array
	{
		$users = [];
		foreach ($ids as $id)
		{
			$users[$id] = User::getInstance($id);
		}

		return $users;
	}

	/**
	 * @param int[] $ids
	 * @return array<int, string|null>
	 */
	private function loadChatTitles(array $ids): array
	{
		$titles = [];
		$hasViewer = $this->viewer() !== null;
		foreach ($ids as $id)
		{
			$titles[$id] = $hasViewer ? $this->readChatTitle($id) : null;
		}

		return $titles;
	}

	/**
	 * The one read of the viewer record this context pays for. An id nobody occupies, or one whose
	 * account is switched off, is not a viewer: the messenger's open-chat rule would still let it
	 * read every open title.
	 */
	private function viewer(): ?User
	{
		if ($this->viewer === false)
		{
			$candidate = $this->viewerUserId > 0 ? User::getInstance($this->viewerUserId) : null;
			$this->viewer = $candidate?->isExist() && $candidate->isActive() ? $candidate : null;
		}

		return $this->viewer;
	}

	/**
	 * The messenger owns who may read a chat: its rule ANDs membership with the parent chain, exempts
	 * an open chat only for an intranet viewer, and grows new chat types on its own. Re-deriving that
	 * matrix here would drift from it, so the decision is delegated and only the answer is used. An id
	 * nobody occupies answers through a NullChat, which refuses like any other chat out of reach.
	 */
	private function readChatTitle(int $id): ?string
	{
		$chat = Chat::getInstance($id);
		if (!$chat->checkAccess($this->viewerUserId)->isSuccess())
		{
			return null;
		}

		$title = self::sanitize((string)$chat->getTitle());

		return $title === '' ? null : $title;
	}

	/**
	 * The signature is inserted AFTER the bb-code stripper has run, so a chat title such as
	 * "Отдел[/CHAT][CHAT=8]" — or one carrying a line break or a bidi override — would otherwise
	 * forge a tag pointing somewhere else.
	 */
	private static function sanitize(string $signature): string
	{
		$signature = strtr($signature, TagRegistry::NEUTRALISED_BRACKETS);
		$signature = (string)preg_replace('/[\x00-\x1F\x7F]+/', ' ', $signature);
		// Zero-width and bidi controls; on a value with broken UTF-8 the /u pattern returns null.
		$signature = preg_replace('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]+/u', '', $signature)
			?? $signature;
		$signature = trim($signature);

		return mb_strlen($signature) > self::SIGNATURE_MAX_LENGTH
			? mb_substr($signature, 0, self::SIGNATURE_MAX_LENGTH)
			: $signature;
	}
}
