<?php

namespace Grocy\Services;

use Gumlet\ImageResize;

class FilesService extends BaseService
{
	const FILE_SERVE_TYPE_PICTURE = 'picture';

	public function __construct()
	{
		parent::__construct();

		$this->StoragePath = GROCY_DATAPATH . '/storage';
		if (!file_exists($this->StoragePath))
		{
			mkdir($this->StoragePath);
		}

		if (GROCY_MODE === 'demo' || GROCY_MODE === 'prerelease')
		{
			$dbSuffix = GROCY_DEFAULT_LOCALE;
			if (defined('GROCY_DEMO_DB_SUFFIX'))
			{
				$dbSuffix = GROCY_DEMO_DB_SUFFIX;
			}

			$this->StoragePath = $this->StoragePath . '/' . $dbSuffix;
			if (!file_exists($this->StoragePath))
			{
				mkdir($this->StoragePath);
			}
		}
	}

	private $StoragePath;

	public function DownscaleImage($group, $fileName, $bestFitHeight = null, $bestFitWidth = null)
	{
		$filePath = $this->GetFilePath($group, $fileName);
		$fileNameWithoutExtension = pathinfo($filePath, PATHINFO_FILENAME);
		$fileExtension = pathinfo($filePath, PATHINFO_EXTENSION);

		$fileNameDownscaled = $fileNameWithoutExtension . '__downscaledto' . ($bestFitHeight ? $bestFitHeight : 'auto') . 'x' . ($bestFitWidth ? $bestFitWidth : 'auto') . '.' . $fileExtension;
		$filePathDownscaled = $this->GetFilePath($group, $fileNameDownscaled);

		try
		{
			if (!file_exists($filePathDownscaled))
			{
				$image = new ImageResize($filePath);

				if ($bestFitHeight !== null && $bestFitHeight !== null)
				{
					$image->resizeToBestFit($bestFitWidth, $bestFitHeight);
				}
				elseif ($bestFitHeight !== null)
				{
					$image->resizeToHeight($bestFitHeight);
				}
				elseif ($bestFitWidth !== null)
				{
					$image->resizeToWidth($bestFitWidth);
				}

				$image->save($filePathDownscaled);
			}
		}
		catch (ImageResizeException $ex)
		{
			return $filePath;
		}

		return $filePathDownscaled;
	}

	public function CountFileReferences($group, $fileName)
	{
		$count = 0;

		if ($group === 'equipmentmanuals')
		{
			$count = $this->DB->equipment()->where('instruction_manual_file_name = :1', $fileName)->count();
		}
		elseif ($group === 'productpictures')
		{
			$count = $this->DB->products()->where('picture_file_name = :1', $fileName)->count();
		}
		elseif ($group === 'userfiles')
		{
			$fileUserfieldTypes = [
				UserfieldsService::USERFIELD_TYPE_FILE,
				UserfieldsService::USERFIELD_TYPE_IMAGE
			];

			$fileFields = $this->DB->userfields()->where('type IN :1', $fileUserfieldTypes)->fetchAll();
			$fileFieldIds = [];
			foreach ($fileFields as $field)
			{
				$fileFieldIds[] = $field->id;
			}

			if (count($fileFieldIds) > 0)
			{
				$allValues = $this->DB->userfield_values()->where('field_id IN :1', $fileFieldIds)->fetchAll();
				$encodedFileName = base64_encode($fileName);

				foreach ($allValues as $valueRow)
				{
					if ($valueRow->value === null || $valueRow->value === '')
					{
						continue;
					}

					$parts = explode('_', $valueRow->value, 2);
					if (count($parts) === 2)
					{
						$storedFile = base64_decode($parts[0]);
						if ($storedFile === $fileName)
						{
							$count++;
						}
					}
				}
			}
		}

		return $count;
	}

	public function DeleteFileIfNotReferenced($group, $fileName)
	{
		if ($this->CountFileReferences($group, $fileName) === 0)
		{
			$this->DeleteFile($group, $fileName);
			return true;
		}
		return false;
	}

	public function DeleteFile($group, $fileName)
	{
		$filePath = $this->GetFilePath($group, $fileName);

		if (file_exists($filePath))
		{
			$fileNameWithoutExtension = pathinfo($filePath, PATHINFO_FILENAME);

			if (getimagesize($filePath) !== false)
			{
				$groupFolderPath = $this->StoragePath . '/' . $group;
				$files = scandir($groupFolderPath);
				foreach ($files as $file)
				{
					if (string_starts_with($file, $fileNameWithoutExtension . '__downscaledto'))
					{
						unlink($this->GetFilePath($group, $file));
					}
				}
			}

			unlink($filePath);
		}
	}

	public function GetFilePath($group, $fileName)
	{
		$groupFolderPath = $this->StoragePath . '/' . $group;

		if (!file_exists($groupFolderPath))
		{
			mkdir($groupFolderPath);
		}

		return $groupFolderPath . '/' . $fileName;
	}
}
