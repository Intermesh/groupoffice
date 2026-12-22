<?php

namespace go\modules\community\files\navigation;

/**
 * The navigation of a module to the folders of its entities, like projects by book and year. Modules register a
 * provider with {@see Navigation::EVENT_PROVIDERS}. The files module and WebDAV show it next to the folders.
 */
abstract class NavigationProvider
{
	/**
	 * The ID of the root, unique among the providers and without "/", like "projects"
	 */
	abstract public function id(): string;

	/**
	 * The name of the root, translated
	 */
	abstract public function name(): string;

	/**
	 * The name of the root folder in WebDAV. Users have it in their connections and shortcuts, so override it when
	 * {@see name()} depends on the language of the user.
	 */
	public function webDavName(): string
	{
		return $this->name();
	}

	/**
	 * The folder at the top level whose folders have the names of the levels, or null when there's none. WebDAV also
	 * shows what users put in those folders themselves.
	 */
	public function folderName(): ?string
	{
		return null;
	}

	/**
	 * Whether the current user may use the navigation, like when they have access to the module
	 */
	public function isAvailable(): bool
	{
		return true;
	}

	/**
	 * What's in a level, as the current user may see it
	 *
	 * A client can send any path, so check every level of it for the current user: a path with a level the user may not
	 * read gives null, and never tells what's there.
	 *
	 * @param string[] $path The IDs of the levels below the root, empty for the root itself
	 * @return NavigationItem[]|null Null when the path doesn't exist for the current user
	 */
	abstract public function children(array $path): ?array;
}
