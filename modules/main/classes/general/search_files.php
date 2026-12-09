<?php

class CSearchFiles
{
	private $startTime;
	private $failPaths = [];
	private $filesCount = 0;
	private $maxFail = 9;
	private $timeLimit = 10;
	private $skipPath = '';
	private $breakPoint = '';

	public function __construct()
	{
		$this->startTime = time();
	}

	public function setMaxFail($maxFail)
	{
		$this->maxFail = $maxFail;
	}

	public function setTimeLimit($timeLimit)
	{
		$this->timeLimit = $timeLimit;
	}

	public function setSkipPath($skipPath)
	{
		$this->skipPath = str_replace('\\', '/', $skipPath);
	}

	public function getFailPaths()
	{
		return $this->failPaths;
	}

	public function getFilesCount()
	{
		return $this->filesCount;
	}

	public function getBreakPoint()
	{
		return $this->breakPoint;
	}

	public function Search($path)
	{
		return $this->searchPath(str_replace('\\', '/', $path));
	}

	private function searchPath($path)
	{
		if (time() - $this->startTime > $this->timeLimit)
		{
			$this->breakPoint = $path;
			return empty($this->failPaths);
		}

		if (count($this->failPaths) > $this->maxFail)
		{
			return false;
		}

		if ($this->skipPath)
		{
			if (!str_starts_with($this->skipPath, str_replace('\\', '/', dirname($path))))
			{
				return null;
			}

			if ($this->skipPath == $path)
			{
				$this->skipPath = '';
			}
		}

		if (is_dir($path))
		{
			if (is_readable($path))
			{
				if (!is_writable($path))
				{
					$this->failPaths[] = $path;
				}

				if ($dir = opendir($path))
				{
					while (false !== $item = readdir($dir))
					{
						if ($item == '.' || $item == '..')
						{
							continue;
						}

						$this->searchPath($path . '/' . $item);
						if ($this->breakPoint)
						{
							break;
						}
					}
					closedir($dir);
				}
			}
			else
			{
				$this->failPaths[] = $path;
			}
		}
		elseif (!$this->skipPath)
		{
			$this->filesCount++;
			if (!is_readable($path) || !is_writable($path))
			{
				$this->failPaths[] = $path;
			}
		}

		return empty($this->failPaths);
	}
}
