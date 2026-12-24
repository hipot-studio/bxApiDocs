<?php

namespace Bitrix\Disk\Integration;

use Bitrix\Disk\Driver;
use Bitrix\Disk\File;
use Bitrix\Disk\Public\Enum\ContentEncryptionState;
use Bitrix\Disk\Internals\FileHelper;
use Bitrix\Disk\TypeFile;
use Bitrix\Disk\View;
use Bitrix\Disk\Uf\BlogPostCommentConnector;
use Bitrix\Disk\Uf\BlogPostConnector;
use Bitrix\Main\Application;
use Bitrix\Main\UI\Viewer\Transformation\CallbackHandler;
use Bitrix\Transformer\DocumentTransformer;
use Bitrix\Transformer\FileTransformer;
use Bitrix\Transformer\InterfaceCallback;
use Bitrix\Transformer\Command;
use Bitrix\Main\Loader;
use Bitrix\Transformer\VideoTransformer;

/**
 * @deprecated
 */
class TransformerManager implements InterfaceCallback
{
	const MODULE_ID = 'disk';
	const PATH = 'disk_preview';

	const COMMAND_STATUS_ERROR = 1000;
	const QUEUE_NAME = 'disk_on_load';

	const PULL_TAG = 'DISKTRANSFORMATION';

	/**
	 * Returns name of this class.
	 * @return string
	 */
	public static function className()
	{
		return get_called_class();
	}

	/**
	 * Function to process results after transformation.
	 *
	 * @param int $status Status of the command.
	 * @param string $command Name of the command.
	 * @param array $params Input parameters of the command.
	 * @param array $result Result of the command from controller
	 *      Here keys are identifiers to result information. If result is file it will be in 'files' array.
	 *      'files' - array of the files, where key is extension, and value is absolute path to the result file.
	 *
	 * This method returns true on success or string on error.
	 *
	 * @return bool|string
	 */
	public static function call($status, $command, $params, $result = array())
	{
		if(isset($params['fileId']) && $params['fileId'] > 0)
		{
			FileTransformer::clearInfoCache($params['fileId']);
		}

		if(!isset($params['id']) || !isset($params['fileId']))
		{
			return 'wrong parameters';
		}

		$file = File::getById($params['id']);
		if(!$file)
		{
			return 'file '.$params['id'].' not found';
		}

		$view = $file->getView();
		if(
			$view->isNeededLimitRightsOnTransformTime(false)
			&& Loader::includeModule('socialnetwork')
		)
		{
			$blogPostIDs = self::getBlogPostIds($file);
			foreach($blogPostIDs as $id)
			{
				\Bitrix\Socialnetwork\ComponentHelper::setBlogPostLimitedViewStatus(array(
					'postId' => $id,
					'show' => true
				));
			}
		}

		static::clearCacheByFile($file);

		return true;
	}

	protected static function clearCacheByFile(File $file)
	{
		Application::getInstance()->getTaggedCache()->clearByTag("disk_file_{$file->getId()}");
		BlogPostConnector::clearCacheByObjectId($file->getId());
		BlogPostCommentConnector::clearCacheByObjectId($file->getId());
	}

	/**
	 * @param string $file Absolute path to the file.
	 * @param string $type Mime-type of the file.
	 * @return bool|int
	 */
	protected static function saveFile($file, $type)
	{
		$fileArray = \CFile::MakeFileArray($file, $type);
		$fileArray['MODULE_ID'] = self::MODULE_ID;

		if(!FileHelper::hasValidFileKeys($fileArray))
		{
			return false;
		}

		$fileId = \CFile::SaveFile($fileArray, self::PATH);
		if($fileId)
		{
			return $fileId;
		}
		return false;
	}

	public static function resetCacheInUfAfterTransformation(\Bitrix\Main\Event $event)
	{
		$bfileId = $event->getParameter('fileId');
		if (!$bfileId)
		{
			return;
		}

		$file = File::load(['=FILE_ID' => $bfileId,]);
		if (!$file)
		{
			return;
		}

		static::clearCacheByFile($file);
	}

	/**
	 * Fill parameters to call FileTransformer::transform().
	 *
	 * @param File $file
	 * @return bool
	 */
	public static function transformToView(File $file)
	{
		if (File::getContentEncryptionResolver()->resolve($file) === ContentEncryptionState::Encrypted)
		{
			return false;
		}

		$transformation = static::buildViewTransformation($file);
		if ($transformation === null)
		{
			return false;
		}

		$result = $transformation['transformer']->transform(
			(int)$file->getFileId(),
			$transformation['formats'],
			self::MODULE_ID,
			[self::className(), CallbackHandler::class],
			$transformation['params'],
		);

		return $result->isSuccess();
	}

	/**
	 * Transformer, formats and params of the conversion the viewer orders for the file. A command with the same
	 * file, formats and params is deduplicated by the transformer, so every caller has to build them here.
	 *
	 * @param File $file
	 * @param int|null $bFileId b_file of a version other than the current one.
	 * @param string|null $name Name of that version: it decides the kind of the conversion.
	 * @return array{transformer: FileTransformer, formats: string[], params: array}|null
	 */
	public static function buildViewTransformation(File $file, ?int $bFileId = null, ?string $name = null): ?array
	{
		if (!Loader::includeModule('transformer'))
		{
			return null;
		}

		if ($name === null)
		{
			$fileExtension = mb_strtolower($file->getExtension());
			$view = $file->getView();
		}
		else
		{
			$fileExtension = mb_strtolower(getFileExtension($name));
			$view = static::getViewByName($name);
		}

		$transformFormats = [$view::getPreviewExtension()];
		$transformParams = [
			'id' => $file->getId(),
			'fileId' => $bFileId ?? $file->getFileId(),
			'queue' => \Bitrix\Main\UI\Viewer\Transformation\TransformerManager::QUEUE_NAME,
		];
		$viewExtension = $view::getViewExtension();
		if ($view::isAlwaysTransformToViewFormat())
		{
			$transformFormats[] = $viewExtension;
		}
		elseif ($fileExtension != $viewExtension && !in_array($fileExtension, $view::getAlternativeExtensions()))
		{
			$transformFormats[] = $viewExtension;
		}

		$transformer = static::getTransformerByFormat($viewExtension);
		if (!$transformer)
		{
			return null;
		}

		return [
			'transformer' => $transformer,
			'formats' => $transformFormats,
			'params' => $transformParams,
		];
	}

	/**
	 * Transformer, formats and params of a picture alone, for a document the viewer does not convert
	 * (xml, epub, office templates and others): the transformer makes the jpg from the source itself.
	 *
	 * @param File $file
	 * @param int|null $bFileId b_file of a version other than the current one.
	 * @return array{transformer: FileTransformer, formats: string[], params: array}|null
	 */
	public static function buildPictureTransformation(File $file, ?int $bFileId = null): ?array
	{
		if (!Loader::includeModule('transformer'))
		{
			return null;
		}

		$transformer = static::getTransformerByFormat(View\Document::getViewExtension());
		if (!$transformer)
		{
			return null;
		}

		return [
			'transformer' => $transformer,
			'formats' => [View\Document::getPreviewExtension()],
			'params' => [
				'id' => $file->getId(),
				'fileId' => $bFileId ?? $file->getFileId(),
				'queue' => \Bitrix\Main\UI\Viewer\Transformation\TransformerManager::QUEUE_NAME,
			],
		];
	}

	/**
	 * @param string $name
	 * @return class-string<View\Base>
	 */
	protected static function getViewByName(string $name): string
	{
		if (TypeFile::isDocument($name))
		{
			return View\Document::class;
		}

		if (TypeFile::isVideo($name))
		{
			return View\Video::class;
		}

		return View\Base::class;
	}

	/**
	 * Fabric method to get transformer class by format.
	 *
	 * @param string $viewFormat Extension of the view.
	 * @return \Bitrix\Transformer\FileTransformer|bool
	 */
	protected static function getTransformerByFormat($viewFormat)
	{
		if($viewFormat == 'mp4')
		{
			return new VideoTransformer();
		}
		elseif($viewFormat == 'pdf')
		{
			return new DocumentTransformer();
		}

		return false;
	}

	/**
	 * Returns true if file had been sent to transform at least once.
	 *
	 * @param File $file
	 * @return bool
	 */
	public static function checkTransformationAttempts(File $file)
	{
		$info = FileTransformer::getTransformationInfoByFile((int)$file->getFileId());
		if($info)
		{
			return true;
		}

		return false;
	}

	/**
	 * Returns array of BlogPost IDs to set limited rights
	 *
	 * @param File $file
	 * @return array
	 */
	public static function getBlogPostIds(File $file)
	{
		$blogPostIDs = array();

		$objects = $file->getAttachedObjects(array('filter' => array('=ENTITY_TYPE' => BlogPostConnector::className())));

		if(!empty($objects))
		{
			foreach($objects as $object)
			{
				$blogPostIDs[] = $object->getEntityId();
			}
		}

		return $blogPostIDs;
	}

	/**
	 * Returns array of SocNetLog IDs to set limited rights
	 *
	 * @param File $file
	 * @return array
	 */
	public static function getSocNetLogIds(File $file)
	{
		$logIds = array();

		if (Loader::includeModule('socialnetwork'))
		{
			$blogPostIDs = self::getBlogPostIds($file);
			if(!empty($blogPostIDs))
			{
				$entryInstance = new \Bitrix\Socialnetwork\Livefeed\BlogPost;
				$socNetLogs = \Bitrix\Socialnetwork\LogTable::getList(array(
					'filter' => array(
						'EVENT_ID' => $entryInstance->getEventId(),
						'SOURCE_ID' => $blogPostIDs,
					)
				))->fetchAll();

				foreach($socNetLogs as $socNetLog)
				{
					$logIds[] = $socNetLog['ID'];
				}
			}
		}

		return $logIds;
	}

	/**
	 * @param int $fileId
	 * @return string
	 */
	protected static function getPullTag($fileId)
	{
		return static::PULL_TAG.$fileId;
	}

	/**
	 * @param File $file
	 * @param int $viewId
	 * @param int $previewId
	 */
	protected static function addToStack(File $file, $viewId = 0, $previewId = 0)
	{
		if($viewId == 0 && $previewId == 0)
		{
			return;
		}
		if(\Bitrix\Main\Loader::includeModule("pull"))
		{
			$params = [];
			if($previewId > 0)
			{
				$params['previewUrl'] = \Bitrix\Main\Engine\UrlManager::getInstance()->create('disk.api.file.showPreview', ['fileId' => $file->getId()]);
			}
			if($viewId > 0)
			{
				$params['viewUrl'] = \Bitrix\Main\Engine\UrlManager::getInstance()->create('disk.api.file.showView', ['fileId' => $file->getId()]);
			}
			\CPullWatch::AddToStack(static::getPullTag($file->getId()), [
				'module_id' => Driver::INTERNAL_MODULE_ID,
				'command' => 'showPreview',
				'params' => $params,
			]);
		}
	}

	/**
	 * @param $fileId
	 * @param $userId
	 * @return bool|string
	 * @throws \Bitrix\Main\LoaderException
	 */
	public static function subscribe($fileId, $userId)
	{
		if(\Bitrix\Main\Loader::includeModule("pull"))
		{
			$pullTag = static::getPullTag($fileId);
			\CPullWatch::Add($userId, $pullTag, true);
			return $pullTag;
		}

		return false;
	}
}
