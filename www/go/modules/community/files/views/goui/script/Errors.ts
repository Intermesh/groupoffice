import {Window} from "@intermesh/goui";

/**
 * Show an error of the server or the browser
 *
 * Window.error() shows its message as HTML, and the messages of the server can have the name of a file in them, which
 * another user chose.
 *
 * @param error An error of a JMAP method, a JavaScript error or a text
 */
export function showError(error: any): Promise<void> {
	console.error(error);
	return Window.error(Window.prepareErrorMessage(error).htmlEncode().replaceAll("\n", "<br>"));
}
