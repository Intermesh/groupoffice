import {FieldSet} from "@intermesh/groupoffice-core";

/**
 * Check if a custom field set is meant for a contact
 *
 * A field set of contacts can be limited to organizations or persons, and to address books. See the filter in
 * the field set dialog (go.modules.community.addressbook.CustomFieldSetDialog).
 *
 * @param fieldSet
 * @param contact The values that the filter is checked against, like isOrganization and addressBookId
 * @param only Check these filter properties only
 */
export function matchesFieldSetFilter(fieldSet: FieldSet, contact: Record<string, any>, only?: string[]): boolean {
	const filter = (fieldSet as FieldSet & { filter?: Record<string, any> }).filter;
	if (!filter || Array.isArray(filter)) {
		// PHP sends an empty filter as an array
		return true;
	}

	for (const name in filter) {
		if (only && !only.includes(name)) {
			continue;
		}

		const v = filter[name];
		// IDs can be strings or numbers
		if (Array.isArray(v) ? !v.some(i => i == contact[name]) : v != contact[name]) {
			return false;
		}
	}

	return true;
}
