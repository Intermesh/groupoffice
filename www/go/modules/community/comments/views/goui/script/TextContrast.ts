/**
 * Makes text readable that HTML from outside, like an imported email, gave a fixed colour that doesn't fit the theme.
 *
 * Mails often set the text to black without a background, which is unreadable on the dark background of a comment in
 * the dark theme. Text with enough contrast keeps its colour, also black text on a white table cell of the mail.
 */

type RGBA = [number, number, number, number];

/**
 * WCAG asks 3:1 for large text and 4.5:1 for normal text. 3 leaves the grey and coloured text of most mails alone.
 */
const MIN_CONTRAST = 3;

const BLACK: RGBA = [0, 0, 0, 1];
const WHITE: RGBA = [255, 255, 255, 1];

const colorCache = new Map<string, RGBA | undefined>();
let canvasCtx: CanvasRenderingContext2D | null | undefined;

/**
 * Converts a computed CSS colour to RGBA. The browser draws it on a canvas, so every colour syntax works, also
 * color-mix() and oklch() that some browsers return as computed value.
 */
function parseColor(color: string): RGBA | undefined {
	if (colorCache.has(color)) {
		return colorCache.get(color);
	}

	let rgba: RGBA | undefined;
	const m = color.match(/^rgba?\(\s*([\d.]+)[,\s]+([\d.]+)[,\s]+([\d.]+)(?:\s*[,\/]\s*([\d.]+)(%?))?\s*\)$/);
	if (m) {
		const a = m[4] === undefined ? 1 : parseFloat(m[4]) / (m[5] ? 100 : 1);
		rgba = [parseFloat(m[1]), parseFloat(m[2]), parseFloat(m[3]), a];
	} else {
		if (canvasCtx === undefined) {
			const canvas = document.createElement("canvas");
			canvas.width = canvas.height = 1;
			canvasCtx = canvas.getContext("2d", {willReadFrequently: true});
		}
		if (canvasCtx) {
			canvasCtx.clearRect(0, 0, 1, 1);
			canvasCtx.fillStyle = "transparent";
			canvasCtx.fillStyle = color;
			canvasCtx.fillRect(0, 0, 1, 1);
			const d = canvasCtx.getImageData(0, 0, 1, 1).data;
			rgba = [d[0], d[1], d[2], d[3] / 255];
		}
	}

	colorCache.set(color, rgba);
	return rgba;
}

/**
 * Paints a colour that may be transparent over an opaque one
 */
function composite(top: RGBA, bottom: RGBA): RGBA {
	const a = top[3];
	return [
		top[0] * a + bottom[0] * (1 - a),
		top[1] * a + bottom[1] * (1 - a),
		top[2] * a + bottom[2] * (1 - a),
		1
	];
}

function luminance(c: RGBA): number {
	const [r, g, b] = c.slice(0, 3).map(v => {
		v /= 255;
		return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4);
	});
	return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

/**
 * The WCAG contrast ratio of two opaque colours, from 1 to 21
 */
function contrast(a: RGBA, b: RGBA): number {
	const la = luminance(a), lb = luminance(b);
	return (Math.max(la, lb) + 0.05) / (Math.min(la, lb) + 0.05);
}

/**
 * Gives low contrast text in the HTML of a comment another colour: the text colour of the theme, or black or white
 * when the HTML has its own background that the theme colour doesn't fit.
 *
 * Only reads the HTML that isn't part of a GOUI component, like the attachments and buttons in the comment. It must be
 * in the document, otherwise the browser doesn't compute the styles, and then it does nothing.
 *
 * @param root The element with the HTML
 */
export function fixTextContrast(root: HTMLElement): void {
	if (!root.isConnected) {
		return;
	}

	const backgrounds = new Map<Element, RGBA>();

	// The colour behind an element: its own background over the backgrounds of its parents
	const backgroundOf = (el: Element | null): RGBA => {
		if (!el) {
			// Nothing paints the page
			return WHITE;
		}
		let bg = backgrounds.get(el);
		if (!bg) {
			const own = parseColor(getComputedStyle(el).backgroundColor);
			bg = own && own[3] >= 1 ? own : (own && own[3] > 0 ? composite(own, backgroundOf(el.parentElement)) : backgroundOf(el.parentElement));
			backgrounds.set(el, bg);
		}
		return bg;
	};

	const themeColor = parseColor(getComputedStyle(root).color);
	if (!themeColor) {
		return;
	}

	// Read everything first and change the classes afterwards, so the browser computes the styles only once
	const fixes: [HTMLElement, string][] = [];

	root.querySelectorAll<HTMLElement>("*").forEach(el => {
		// Skip the components in the comment and elements without text of their own
		if (el.closest(".goui") !== root || !Array.from(el.childNodes).some(n => n.nodeType === Node.TEXT_NODE && n.textContent!.trim() !== "")) {
			return;
		}

		const bg = backgroundOf(el);
		const color = parseColor(getComputedStyle(el).color);
		if (!color || contrast(composite(color, bg), bg) >= MIN_CONTRAST) {
			return;
		}

		let cls: string;
		if (contrast(composite(themeColor, bg), bg) >= MIN_CONTRAST) {
			cls = "text-contrast-theme";
		} else {
			cls = contrast(BLACK, bg) >= contrast(WHITE, bg) ? "text-contrast-dark" : "text-contrast-light";
		}
		fixes.push([el, cls]);
	});

	fixes.forEach(([el, cls]) => el.classList.add(cls));
}
