<?php

namespace go\modules\community\files\service;

/**
 * What {@see FilesService::add()} does when the folder has a file with the same name
 */
enum OnExists
{
	/** Add a number to the name, like "name (1).txt" */
	case Rename;
	/** Replace the content of the existing file, which keeps the old content as a version */
	case Replace;
	/** Throw {@see FileExists} */
	case Fail;
}
