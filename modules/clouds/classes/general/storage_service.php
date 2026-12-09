<?php
IncludeModuleLangFile(__FILE__);

abstract class CCloudStorageService
{
	protected $verb = '';
	protected $host = '';
	protected $url = '';

	protected $errno = 0;
	protected $errstr = '';

	protected $status = 0;
	protected $headers = /*.(array[string]string).*/[];
	protected $result = '';

	public $tokenHasExpired = false;
	protected $streamTimeout = 0;

	/**
	 * @return CCloudStorageService
	 * @deprecated
	*/
	abstract public function GetObject();

	/**
	 * @return string
	*/
	abstract public function GetID();

	/**
	 * @return string
	*/
	abstract public function GetName();

	/**
	 * @return array
	*/
	abstract public function GetLocationList();

	/**
	 * @param array $arBucket
	 * @param bool $bServiceSet
	 * @param string $cur_SERVICE_ID
	 * @param bool $bVarsFromForm
	 * @return string
	*/
	abstract public function GetSettingsHTML($arBucket, $bServiceSet, $cur_SERVICE_ID, $bVarsFromForm);

	/**
	 * @param array $arBucket
	 * @param array|null & $arSettings
	 * @return bool
	*/
	abstract public function CheckSettings($arBucket, &$arSettings);

	/**
	 * @param array $arBucket
	 * @return bool
	*/
	abstract public function CreateBucket($arBucket);

	/**
	 * @param array $arBucket
	 * @return bool
	*/
	abstract public function DeleteBucket($arBucket);

	/**
	 * @param array $arBucket
	 * @return bool
	*/
	abstract public function IsEmptyBucket($arBucket);

	/**
	 * @param array $arBucket
	 * @param mixed $arFile
	 * @param bool $encoded
	 * @return string
	*/
	public function GetFileSRC($arBucket, $arFile, $encoded = true)
	{
		return '';
	}

	/**
	 * @param array $arBucket
	 * @param string $filePath
	 * @return bool
	*/
	abstract public function FileExists($arBucket, $filePath);

	/**
	 * @param array $arBucket
	 * @param mixed $arFile
	 * @param string $filePath
	 * @return string|false
	*/
	abstract public function FileCopy($arBucket, $arFile, $filePath);

	/**
	 * @param array $arBucket
	 * @param mixed $arFile
	 * @param string $filePath
	 * @return bool
	*/
	public function DownloadToFile($arBucket, $arFile, $filePath)
	{
		$url = $this->GetFileSRC($arBucket, $arFile);

		$this->status = 0;
		$this->verb = 'GET';
		$this->url = $url;
		$this->headers = [];
		$this->errno = 0;
		$this->errstr = '';
		$this->result = '';

		$request = new Bitrix\Main\Web\HttpClient([
			'streamTimeout' => $this->streamTimeout,
		]);
		$result = $request->download($url, $filePath);

		$this->status = $request->getStatus();
		foreach ($request->getHeaders() as $key => $value)
		{
			$this->headers[$key] = is_array($value) ? $value[0] : $value;
		}

		if ($this->status == 404 || $this->status == 403)
		{
			return false;
		}

		if ($result === false && defined('BX_CLOUDS_ERROR_DEBUG') && $request->getError())
		{
			foreach ($request->getError() as $code => $error)
			{
				$this->errstr .= $code . ': ' . $error . "\n";
			}
			AddMessage2Log($this);
		}

		return $result;
	}

	/**
	 * @param array $arBucket
	 * @param string $filePath
	 * @return bool
	*/
	abstract public function DeleteFile($arBucket, $filePath);

	/**
	 * @param array $arBucket
	 * @param string $filePath
	 * @param mixed $arFile
	 * @return bool
	*/
	abstract public function SaveFile($arBucket, $filePath, $arFile);

	/**
	 * @param array $arBucket
	 * @param string $filePath
	 * @param bool $bRecursive
	 * @return array|false
	*/
	abstract public function ListFiles($arBucket, $filePath, $bRecursive = false);

	/**
	 * @param array $arBucket
	 * @param string $filePath
	 * @param bool $bRecursive
	 * @param int $pageSize
	 * @param string $pageMarker
	 * @return array|false
	*/
	public function ListFilesEx($arBucket, $filePath, $bRecursive = false, $pageSize = 0, $pageMarker = '')
	{
		return $this->ListFiles($arBucket, $filePath, $bRecursive);
	}

	/**
	 * @param array $arBucket
	 * @param string $filePath
	 * @return null|false|array
	*/
	public function GetFileInfo($arBucket, $filePath)
	{
		return null; // not implemented
	}

	/**
	 * @param array $arBucket
	 * @param string $sourcePath
	 * @param string $targetPath
	 * @param bool $overwrite
	 * @return bool
	*/
	public function FileRename($arBucket, $sourcePath, $targetPath, $overwrite = true)
	{
		if ($this->FileExists($arBucket, $sourcePath))
		{
			$contentType = $this->headers['Content-Type'];
		}
		else
		{
			return false;
		}

		if ($this->FileExists($arBucket, $targetPath))
		{
			if (!$overwrite)
			{
				return false;
			}

			if (!$this->DeleteFile($arBucket, $targetPath))
			{
				return false;
			}
		}

		$arFile = [
			'SUBDIR' => '',
			'FILE_NAME' => ltrim($sourcePath, '/'),
			'CONTENT_TYPE' => $contentType,
		];

		if (!$this->FileCopy($arBucket, $arFile, $targetPath))
		{
			return false;
		}

		if (!$this->DeleteFile($arBucket, $sourcePath))
		{
			return false;
		}

		return true;
	}

	/**
	 * @param array $arBucket
	 * @param mixed & $NS
	 * @param string $filePath
	 * @param float $fileSize
	 * @param string $ContentType
	 * @return bool
	*/
	abstract public function InitiateMultipartUpload($arBucket, &$NS, $filePath, $fileSize, $ContentType);

	/**
	 * @return float
	*/
	abstract public function GetMinUploadPartSize();

	/**
	 * @param array $arBucket
	 * @param mixed & $NS
	 * @param string $data
	 * @return bool
	*/
	abstract public function UploadPart($arBucket, &$NS, $data);

	/**
	 * @param array $arBucket
	 * @param mixed & $NS
	 * @param string $data
	 * @param int $part_no
	 * @return bool
	*/
	public function UploadPartNo($arBucket, &$NS, $data, $part_no)
	{
		return false;
	}

	/**
	 * @param array $arBucket
	 * @param mixed & $NS
	 * @return bool
	*/
	abstract public function CompleteMultipartUpload($arBucket, &$NS);

	/**
	 * @param array $arBucket
	 * @param mixed & $NS
	 * @return void
	*/
	public function CancelMultipartUpload($arBucket, &$NS)
	{
	}

	/**
	 * Reports whether the storage service can produce presigned URLs that allow
	 * a client to upload directly to the cloud without proxying through PHP.
	 * Subclasses backed by an S3-compatible API should override and return true.
	 *
	 * @return bool
	 */
	public function supportsPresignedUrls(): bool
	{
		return false;
	}

	/**
	 * Generates a presigned URL for uploading a single part of an in-progress
	 * multipart upload. Caller must have an active multipart session (see
	 * InitiateMultipartUpload) and pass the session state as $uploadInfo.
	 *
	 * @param array $arBucket Bucket descriptor.
	 * @param array $uploadInfo The same array filled by InitiateMultipartUpload
	 *  (must contain UploadId and filePath).
	 * @param int $partNumber 1-based part number (matches S3 PartNumber semantics).
	 * @param int $expires Time-to-live in seconds.
	 * @return string|null Full HTTPS URL or null if presigned URLs are not supported.
	 */
	public function PresignMultiPartUrl(array $arBucket, array $uploadInfo, int $partNumber, int $expires, ?int $contentLength = null): ?string
	{
		return null;
	}

	/**
	 * @param string $name
	 * @param string $value
	 * @return void
	*/
	public function SetHeader($name, $value)
	{
	}

	/**
	 * @param string $name
	 * @return void
	 */
	public function UnsetHeader($name)
	{
	}

	/**
	 * @param bool $state
	 * @return void
	 */
	public function SetPublic($state = true)
	{
	}

	/**
	 * @return array
	*/
	public function getHeaders()
	{
		return $this->headers;
	}

	/**
	 * @return int
	*/
	public function GetLastRequestStatus()
	{
		return $this->status;
	}

	/**
	 * @param string $headerName
	 * @return string
	*/
	public function GetLastRequestHeader($headerName)
	{
		$loweredName = mb_strtolower($headerName);
		foreach ($this->headers as $name => $value)
		{
			if (mb_strtolower($name) === $loweredName)
			{
				return $value;
			}
		}
		return '';
	}

	/**
	 * @return static
	*/
	public static function GetObjectInstance()
	{
		return new static();
	}

	/** @phpstan-impure */
	public function formatError()
	{
		if ($this->errno > 0)
		{
			return GetMessage('CLO_STORAGE_HTTP_ERROR', [
				'#verb#' => $this->verb,
				'#url#' => $this->url,
				'#errno#' => $this->errno,
				'#errstr#' => $this->errstr,
			]);
		}
		return '';
	}
}
