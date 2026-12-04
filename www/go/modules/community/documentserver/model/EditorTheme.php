<?php

namespace go\modules\community\documentserver\model;

/**
 * The light or dark theme of the editor, from the colour scheme of the user in GroupOffice
 *
 * The page around the editor gets the colour of the editor's header, so browsers that colour their title bar after the
 * page, like Safari, show the same colour.
 */
final class EditorTheme
{
	/**
	 * The header colours of the default themes of Euro-Office and ONLYOFFICE, "theme-white" and "theme-night"
	 */
	private const COLORS = ['light' => '#f3f3f3', 'dark' => '#222222'];

	/**
	 * The editor theme, for "uiTheme" in the customization of the editor config
	 *
	 * @param string|null $scheme "light", "dark" or "system", see {@see \go\core\model\User::$themeColorScheme}. Null
	 *   for a guest, who gets the scheme of the system.
	 */
	public static function uiTheme(?string $scheme): string
	{
		return match ($scheme) {
			'light' => 'theme-white',
			'dark' => 'theme-night',
			default => 'theme-system'
		};
	}

	/**
	 * Meta tags and a style for the head of the page around the editor, in the colour of the editor's header
	 *
	 * @param string|null $scheme See {@see uiTheme()}
	 */
	public static function head(?string $scheme): string
	{
		if (isset(self::COLORS[$scheme])) {
			$color = self::COLORS[$scheme];
			return '<meta name="color-scheme" content="' . $scheme . '">'
				. '<meta name="theme-color" content="' . $color . '">'
				. '<style>html,body{background-color:' . $color . '}</style>';
		}

		$html = '<meta name="color-scheme" content="light dark">';
		$style = '';
		foreach (self::COLORS as $name => $color) {
			$html .= '<meta name="theme-color" media="(prefers-color-scheme: ' . $name . ')" content="' . $color . '">';
			$style .= '@media (prefers-color-scheme: ' . $name . '){html,body{background-color:' . $color . '}}';
		}
		return $html . '<style>' . $style . '</style>';
	}
}
