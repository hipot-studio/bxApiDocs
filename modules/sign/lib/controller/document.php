<?php

namespace Bitrix\Sign\Controller;

use Bitrix\Main\ArgumentNullException;
use Bitrix\Main\ArgumentTypeException;
use Bitrix\Main\Engine\Response\BFile;
use Bitrix\Main\Response;
use Bitrix\Main\Error;
use Bitrix\Sign\Access\AccessController;
use Bitrix\Sign\Access\ActionDictionary;
use Bitrix\Sign\Access\Permission\PermissionDictionary;
use Bitrix\Sign\Access\Permission\SignPermissionDictionary;
use Bitrix\Sign\Document as DocumentCore;
use Bitrix\Sign\Document\Status;
use Bitrix\Sign\File;
use Bitrix\Sign\Integration\CRM;
use Bitrix\Sign\Item;
use Bitrix\Sign\Operation\CheckDocumentAccess;
use Bitrix\Sign\Proxy;
use Bitrix\Sign\Service;
use Bitrix\Sign\Type\BlockCode;
use Bitrix\Sign\Type\Document\EntityType as DocumentEntityType;
use Bitrix\Sign\Type\DocumentScenario;
use Bitrix\Sign\Type\Member\EntityType;

class Document extends Controller
{
	public function getDefaultPreFilters(): array
	{
		return [
			new \Bitrix\Main\Engine\ActionFilter\Authentication(),
			new \Bitrix\Main\Engine\ActionFilter\Csrf(),
			new \Bitrix\Sign\Controller\ActionFilter\Extranet(),
		];
	}

	public function configureActions(): array
	{
		$actionsConfiguration = parent::configureActions();
		$actionsConfiguration['downloadResultFile']['-prefilters'] = [
			\Bitrix\Main\Engine\ActionFilter\Csrf::class,
		];

		return $actionsConfiguration;
	}

	/**
	 * Gets document for Rendering
	 *
	 * @param string $documentHash Document hash.
	 * @param string|null $memberHash Member hash.
	 * @return Response
	 */
	public function getFileForSrcAction(string $documentHash, ?string $memberHash = null): Response
	{
		$response = \Bitrix\Main\Context::getCurrent()->getResponse();
		$document = DocumentCore::getByHash($documentHash);
		if ($document)
		{

			$data = [
				'documentHash' => $document->getHash(),
				'secCode' => $document->getSecCode(),
			];

			if ($memberHash)
			{
				$data['memberHash'] = $memberHash;
			}
			$fileToken = Proxy::sendCommand('document.file.getFileToken', $data);

			if ($fileToken)
			{
				$this->prepareFileResponse($document, $fileToken);

				return $response;
			}

			if (!$memberHash)
			{
				$file = $document->getResultFile();
				if ($file && $file->isExist())
				{
					\CFile::viewByUser($file->getId(), [
						'attachment_name' => $this->getDocumentFilenameForResponse($document),
					]);
				}

				return $response;
			}
		}

		return $response;
	}

	/**
	 * Download result file for document by its hash
	 *
	 * @param string $documentHash
	 * @return BFile|array
	 */
	public function downloadResultFileAction(string $documentHash): BFile|array
	{
		$document = DocumentCore::getByHash($documentHash);
		if (!$document)
		{
			$this->addError(new Error('Document not found'));

			return [];
		}

		$newDocumentItem = \Bitrix\Sign\Service\Container::instance()
			->getDocumentService()
			->getById($document->getId())
		;
		if ($newDocumentItem === null)
		{
			$this->addError(new Error('Document not found'));

			return [];
		}

		$result = $this->checkDownloadAccess($newDocumentItem);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return [];
		}

		if ($document->getProcessingStatus() !== Status::READY)
		{
			$this->addError(new Error('Wrong status'));

			return [];
		}

		$file = $document->getResultFile();
		if (!$file || !$file->isExist())
		{
			$this->addError(new Error('No result file'));

			return [];
		}

		return BFile::createByFileId(
			$file->getId(),
			$this->getDocumentFilenameForResponse($document),
		)->showInline(false);
	}

	public function restoreRequisiteFieldsAction(
		int $presetId,
		string $code,
		?int $documentId = null,
		?string $documentUid = null,
	): void
	{
		$document = $this->resolveDocument($documentId, $documentUid);
		$editAction = $document === null ? null : $this->resolveDocumentEditAction($document);
		$createAction = $document === null ? null : $this->resolveDocumentCreateAction($document);
		$accessController = $this->getAccessController();
		if (
			$document === null
			|| $editAction === null
			|| $createAction === null
			|| !$accessController->check($createAction)
			|| !$accessController->checkByItem($editAction, $document)
		)
		{
			$this->addError(new Error('Access denied', 'ACCESS_DENIED'));

			return;
		}

		$ownerTypeId = $this->resolveRequisiteOwnerTypeId($document, $presetId, $code);
		if ($ownerTypeId === null)
		{
			$this->addError(new Error('Invalid requisite field set', 'INVALID_REQUISITE_FIELD_SET'));

			return;
		}

		$this->restoreDefaultFieldSet($ownerTypeId, $presetId);
	}

	/**
	 * @param DocumentCore $document
	 * @param $fileToken
	 * @throws ArgumentNullException
	 * @throws ArgumentTypeException
	 */
	private function prepareFileResponse(DocumentCore $document, $fileToken)
	{
		$url = Proxy::getCommandUrl('document.file.getFileContent', [
			'data' => [
				'documentHash' => $document->getHash(),
				'fileToken' => $fileToken,
			],
		]);

		$response = \Bitrix\Main\Application::getInstance()->getContext()->getResponse();
		$response->addHeader('Location', $url);
	}

	private function getDocumentFilenameForResponse(DocumentCore $document): string
	{
		return 'Smart_Document_' . $document->getEntityId() . '.pdf';
	}

	private function checkDownloadAccess(\Bitrix\Sign\Item\Document $document): \Bitrix\Main\Result
	{
		$result = (new CheckDocumentAccess($document, SignPermissionDictionary::SIGN_MY_SAFE_DOCUMENTS))->launch();
		if ($result->isSuccess())
		{
			return $result;
		}

		return (new CheckDocumentAccess($document, PermissionDictionary::SIGN_CRM_SMART_DOCUMENT_READ))->launch();
	}

	protected function getAccessController(): AccessController
	{
		return new AccessController((int)$this->getCurrentUser()?->getId());
	}

	protected function restoreDefaultFieldSet(int $ownerTypeId, int $presetId): void
	{
		\Bitrix\Crm\Integration\Sign\Form::restoreDefaultFieldSet($ownerTypeId, $presetId);
	}

	private function resolveDocument(?int $documentId, ?string $documentUid): ?Item\Document
	{
		$documentRepository = Service\Container::instance()->getDocumentRepository();
		if ($documentId !== null)
		{
			$document = $documentRepository->getById($documentId);
			if ($documentUid !== null && $document?->uid !== $documentUid)
			{
				return null;
			}

			return $document;
		}

		return $documentUid === null || $documentUid === ''
			? null
			: $documentRepository->getByUid($documentUid)
		;
	}

	private function resolveRequisiteOwnerTypeId(Item\Document $document, int $presetId, string $code): ?int
	{
		if ($document->scenario === null && $document->entityType === DocumentEntityType::SMART)
		{
			return $this->resolveLegacyRequisiteOwnerTypeId($document, $presetId, $code);
		}

		if (DocumentScenario::isB2EScenario($document->scenario) && $code !== BlockCode::MY_REQUISITES)
		{
			return null;
		}

		[$memberEntityType, $ownerTypeId] = match ($code)
		{
			BlockCode::MY_REQUISITES => [EntityType::COMPANY, CRM::getOwnerTypeCompany()],
			BlockCode::REQUISITES => [EntityType::CONTACT, CRM::getOwnerTypeContact()],
			default => [null, null],
		};

		if ($memberEntityType === null || $ownerTypeId <= 0)
		{
			return null;
		}

		$hasMatchingMember = Service\Container::instance()
			->getMemberRepository()
			->existsByDocumentIdAndEntityTypeAndPresetId(
				$document->id,
				$memberEntityType,
				$presetId,
			)
		;

		return $hasMatchingMember ? $ownerTypeId : null;
	}

	protected function resolveLegacyRequisiteOwnerTypeId(
		Item\Document $document,
		int $presetId,
		string $code,
	): ?int
	{
		$legacyDocument = DocumentCore::getById((int)$document->id);
		if ($legacyDocument === null)
		{
			return null;
		}

		[$ownerTypeId, $expectedPresetId] = match ($code)
		{
			BlockCode::MY_REQUISITES => [
				CRM::getOwnerTypeCompany(),
				CRM::getMyDefaultPresetId($legacyDocument->getEntityId(), $legacyDocument->getCompanyId()),
			],
			BlockCode::REQUISITES => [
				CRM::getOwnerTypeContact(),
				CRM::getOtherSidePresetId($legacyDocument->getEntityId()),
			],
			default => [null, null],
		};

		return $ownerTypeId > 0 && $expectedPresetId === $presetId ? $ownerTypeId : null;
	}

	private function resolveDocumentEditAction(Item\Document $document): ?string
	{
		return match (true)
		{
			DocumentScenario::isB2BScenario($document->scenario) => ActionDictionary::ACTION_DOCUMENT_EDIT,
			DocumentScenario::isB2EScenario($document->scenario) => ActionDictionary::ACTION_B2E_DOCUMENT_EDIT,
			$document->scenario === null && $document->entityType === DocumentEntityType::SMART =>
				ActionDictionary::ACTION_DOCUMENT_EDIT,
			default => null,
		};
	}

	private function resolveDocumentCreateAction(Item\Document $document): ?string
	{
		return match (true)
		{
			DocumentScenario::isB2BScenario($document->scenario) => ActionDictionary::ACTION_DOCUMENT_ADD,
			DocumentScenario::isB2EScenario($document->scenario) => ActionDictionary::ACTION_B2E_DOCUMENT_ADD,
			$document->scenario === null && $document->entityType === DocumentEntityType::SMART =>
				ActionDictionary::ACTION_DOCUMENT_ADD,
			default => null,
		};
	}
}
