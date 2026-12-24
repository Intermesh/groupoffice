import {comp, Component, EntityID} from "@intermesh/goui";

/**
 * Get the text around what the user searches for in the content of files, as safe HTML by ID. Files without a match in
 * their content are left out.
 */
export type SnippetProvider = (ids: EntityID[], text: string) => Promise<Record<EntityID, string>>;

/**
 * Shows in the results of a search where the text is in the content of a file. A module that indexes the content sets
 * the provider.
 */
class SearchSnippets {
	public provider?: SnippetProvider;

	private static readonly MAX_IDS = 100;
	private pending: {id: EntityID, text: string, cmp: Component}[] = [];

	/**
	 * A line with the text around the match, hidden until there is one
	 */
	public create(id: EntityID, text: string): Component {
		const cmp = comp({cls: "files-row-snippet", hidden: true});
		if (this.provider && text) {
			if (!this.pending.length) {
				// the rows of a table are made together, so they go in one request
				setTimeout(() => void this.load());
			}
			this.pending.push({id, text, cmp});
		}
		return cmp;
	}

	private async load() {
		const pending = this.pending;
		this.pending = [];
		for (const text of new Set(pending.map(p => p.text))) {
			const items = pending.filter(p => p.text === text);
			for (let i = 0; i < items.length; i += SearchSnippets.MAX_IDS) {
				const part = items.slice(i, i + SearchSnippets.MAX_IDS);
				// the results are complete without it
				const snippets = await this.provider!(part.map(p => p.id), text).catch((): Record<EntityID, string> => ({}));
				for (const {id, cmp} of part) {
					if (snippets[id]) {
						cmp.html = snippets[id];
						cmp.hidden = false;
					}
				}
			}
		}
	}
}

export const searchSnippets = new SearchSnippets();
