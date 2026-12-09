<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Integration\Rag\Repository;

use Bitrix\Bizproc\Internal\Integration\Rag\DocumentFieldTypes\RagKnowledgeBaseType;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Bizproc\Workflow\Template\WorkflowTemplateSettingsTable;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\Security\Sign\BadSignatureException;
use Bitrix\Main\Security\Sign\Signer;

/**
 * Which knowledge base belongs to which AI agent. The pair is stored as a setting of the template under a name
 * the server reserves ({@see WorkflowTemplateSettingsTable::RESERVED_NAME_PREFIX}), and every path that writes
 * template fields drops such names, so only this repository creates a binding. The name is not trusted on its
 * own, because rows written under it before it was reserved are still in the store: the value carries a
 * signature of the pair it binds {@see self::bindingValue()}, so a row the server never wrote binds nothing.
 * The binding names no user: the right to a base is the right to the agent that owns it, so a transfer of the
 * agent needs no write here.
 */
final class KnowledgeBaseTemplateBindingRepository
{
	/**
	 * The mark of a value this repository signed, and the way a binding is told apart from a row planted
	 * under the reserved name before the name was reserved. Such rows are left in the store - the table is
	 * a large one and a sweep of it buys nothing - so every read here answers by the signature alone, and a
	 * row without one is inert: it is no binding {@see self::isBound()} and no reason to hold the
	 * transitional rule back {@see self::isLegacyBound()}.
	 */
	public const SIGNED_VALUE_PREFIX = 'v1.';

	/** Scopes the signature to the binding, so a signature of anything else is not a value of one. */
	private const SIGNATURE_SALT = 'bizproc_rag_kb_binding';

	/** @var array<string, bool> "templateId:uid" => the stored answer, kept for the hit */
	private array $bindings = [];

	/** @var array<string, bool> uid => whether any template carries its binding, kept for the hit */
	private array $boundAnywhere = [];

	/** @var array<int, array{author: int, owner: int}> templateId => CREATED_BY and ACTIVATED_BY, 0 for absent */
	private array $templateOwnership = [];

	private ?Signer $signer = null;

	/**
	 * The write is load-bearing: without it the author does not reach their own base, so a failure is raised
	 * and never swallowed - the caller rolls the creation of the base back by it.
	 *
	 * @throws ArgumentException a base or a template the binding cannot be made of
	 * @throws PersistenceException the row was refused by the store
	 */
	public function bind(string $uid, int $templateId): void
	{
		if ($uid === '')
		{
			throw new ArgumentException('Knowledge base uid is empty', 'uid');
		}

		if ($templateId <= 0)
		{
			throw new ArgumentException('Template id is not positive', 'templateId');
		}

		if ($this->isBound($uid, $templateId))
		{
			return;
		}

		$result = WorkflowTemplateSettingsTable::add([
			'TEMPLATE_ID' => $templateId,
			'NAME' => $this->settingName($uid),
			'VALUE' => $this->bindingValue($uid, $templateId),
		]);

		if (!$result->isSuccess())
		{
			throw new PersistenceException(implode('; ', $result->getErrorMessages()));
		}

		$this->bindings[$this->bindingKey($uid, $templateId)] = true;
		$this->boundAnywhere[$uid] = true;
	}

	public function isBound(string $uid, int $templateId): bool
	{
		if ($uid === '' || $templateId <= 0)
		{
			return false;
		}

		return $this->bindings[$this->bindingKey($uid, $templateId)] ??= $this->readBinding($uid, $templateId);
	}

	/**
	 * Transitional rule for the bases created before the binding existed: such a base is reachable through the
	 * constant that names it, but only while the base, the authorship of the agent and its ownership are in one
	 * pair of hands. The constants are user input, so a planted uid buys nothing - the author of the agent of
	 * the attacker is the attacker. A handed-over agent is outside the rule: a transfer writes ACTIVATED_BY
	 * alone, so its new owner would be handed every base the previous one ever authored. The price is accepted -
	 * the old base of a transferred agent becomes unreachable and its owner creates a new one.
	 *
	 * The rule stands in for a binding that was never written, so a uid the server has bound anywhere stands
	 * outside it. Without that the agent handed over is reclaimed through the door it came in: its previous
	 * owner stays the author of the base, so an agent of their own with the uid in its constant is authored,
	 * owned and filled by one and the same person, and every half of the rule holds.
	 */
	public function isLegacyBound(string $uid, int $templateId, int $baseAuthorUserId): bool
	{
		if ($uid === '' || $templateId <= 0 || $baseAuthorUserId <= 0)
		{
			return false;
		}

		['author' => $author, 'owner' => $owner] = $this->readTemplateOwnership($templateId);
		if ($author !== $baseAuthorUserId || $author !== $owner)
		{
			return false;
		}

		if (!in_array($uid, $this->knowledgeBaseConstants($templateId), true))
		{
			return false;
		}

		return !$this->isBoundToAnyTemplate($uid);
	}

	/**
	 * The name is in the filter and it is compared here as well: the store answers a filter on NAME in the
	 * collation of the column, so its rows are a superset of the binding, and the strict comparison below picks
	 * the binding out of it - name and value together, both written by the server. The filter also keeps the
	 * read bounded: the settings of a template are named by the user and nothing limits how many there are.
	 */
	private function readBinding(string $uid, int $templateId): bool
	{
		$name = $this->settingName($uid);
		$rows = WorkflowTemplateSettingsTable::getList([
			'select' => ['NAME', 'VALUE'],
			'filter' => ['=TEMPLATE_ID' => $templateId, '=NAME' => $name],
		])->fetchAll();

		foreach ($rows as $row)
		{
			if ($row['NAME'] === $name && $this->isBindingValue($row['VALUE'], $uid, $templateId))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether any template at all carries the binding of this uid. The read is by NAME alone, which the store
	 * answers through the index the name shares with the value, and it is asked on the transitional path only -
	 * a base that has a binding is answered by {@see self::isBound()} a query earlier.
	 */
	private function isBoundToAnyTemplate(string $uid): bool
	{
		return $this->boundAnywhere[$uid] ??= $this->readAnyBinding($uid);
	}

	private function readAnyBinding(string $uid): bool
	{
		$name = $this->settingName($uid);
		$rows = WorkflowTemplateSettingsTable::getList([
			'select' => ['TEMPLATE_ID', 'NAME', 'VALUE'],
			'filter' => ['=NAME' => $name],
		])->fetchAll();

		foreach ($rows as $row)
		{
			if ($row['NAME'] === $name && $this->isBindingValue($row['VALUE'], $uid, (int)$row['TEMPLATE_ID']))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * The value the server gives a binding: a signature over the pair the row binds, kept under a mark that
	 * says the server wrote it. The name alone is no longer enough to trust a row - the reserved names are
	 * dropped from everything a user saves, but rows written under them before they were reserved are still
	 * in the store, and nothing tells them from a binding by name. Signing the pair leaves them nothing to
	 * be: the value cannot be guessed without the key of the portal, and the value of one binding is not the
	 * value of another, so a row copied from a template of one's own binds nothing either.
	 */
	private function bindingValue(string $uid, int $templateId): string
	{
		return self::SIGNED_VALUE_PREFIX
			. $this->signer()->getSignature($this->signedMessage($uid, $templateId), self::SIGNATURE_SALT)
		;
	}

	private function isBindingValue(mixed $value, string $uid, int $templateId): bool
	{
		if (!is_string($value) || !str_starts_with($value, self::SIGNED_VALUE_PREFIX))
		{
			return false;
		}

		$signature = substr($value, strlen(self::SIGNED_VALUE_PREFIX));

		try
		{
			return $this->signer()->validate(
				$this->signedMessage($uid, $templateId),
				$signature,
				self::SIGNATURE_SALT,
			);
		}
		catch (BadSignatureException)
		{
			// a value shaped like a signature but spelled with anything else is not one
			return false;
		}
	}

	private function signedMessage(string $uid, int $templateId): string
	{
		return $templateId . ':' . $uid;
	}

	private function signer(): Signer
	{
		return $this->signer ??= new Signer();
	}

	/** @return array{author: int, owner: int} 0 where the template carries none - never an answer to compare */
	private function readTemplateOwnership(int $templateId): array
	{
		if (!isset($this->templateOwnership[$templateId]))
		{
			$row = WorkflowTemplateTable::getRow([
				'select' => ['CREATED_BY', 'ACTIVATED_BY'],
				'filter' => ['=ID' => $templateId],
			]);

			$this->templateOwnership[$templateId] = [
				'author' => (int)($row['CREATED_BY'] ?? 0),
				'owner' => (int)($row['ACTIVATED_BY'] ?? 0),
			];
		}

		return $this->templateOwnership[$templateId];
	}

	/**
	 * Uids the constants of the template point at: the type is a string one and may hold several values, so
	 * anything but a non-empty string is not a uid.
	 *
	 * @return list<string>
	 */
	private function knowledgeBaseConstants(int $templateId): array
	{
		$uids = [];
		$constants = (array)\CBPWorkflowTemplateLoader::getTemplateConstants($templateId);

		foreach ($constants as $constant)
		{
			if (!is_array($constant) || ($constant['Type'] ?? null) !== RagKnowledgeBaseType::getType())
			{
				continue;
			}

			foreach ((array)($constant['Default'] ?? []) as $value)
			{
				if (is_string($value) && $value !== '')
				{
					$uids[] = $value;
				}
			}
		}

		return $uids;
	}

	private function settingName(string $uid): string
	{
		return WorkflowTemplateSettingsTable::RESERVED_NAME_PREFIX . $uid;
	}

	private function bindingKey(string $uid, int $templateId): string
	{
		return $templateId . ':' . $uid;
	}
}
