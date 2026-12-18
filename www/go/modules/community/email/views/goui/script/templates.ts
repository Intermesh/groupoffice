import {EntityID} from "@intermesh/goui";
import {client, emailTemplateDS} from "@intermesh/groupoffice-core";
import {DraftAttachment} from "./compose.js";
import {editableHtml} from "./MessageHtml.js";
import {showImages} from "./images.js";

/**
 * An e-mail template of this module, filled for a message
 */
export interface FilledTemplate {
	templateId: EntityID,
	name: string,
	subject: string,
	/** Sanitised, with its images as in the editor. "{body}" is where the text of the message goes. */
	html: string,
	attachments: DraftAttachment[]
}

interface TemplatePart {
	blobId: string,
	name: string,
	type: string,
	size: number
}

/**
 * Fill a template for a message, see Email/fillTemplate
 *
 * @param identityId The identity the message is sent from
 * @param templateId The template, or undefined for the default one of the account or user
 * @param to The address the message is written to: its contact fills the template
 * @return Null when there's no default template
 */
export async function fillTemplate(identityId: EntityID, templateId?: EntityID, to?: string): Promise<FilledTemplate | null> {
	const result = await client.jmap("Email/fillTemplate", {identityId, templateId, to});
	if (!result.templateId) {
		return null;
	}
	const inline = (result.inline as TemplatePart[]).map(p => ({
		partId: p.blobId, blobId: p.blobId, size: p.size, name: p.name, type: p.type, cid: p.blobId, disposition: "inline"
	}));
	// the template is HTML that someone typed, which may be another user who shares it
	const html = (await showImages(editableHtml(result.html, true), inline)).html;
	return {
		templateId: result.templateId,
		name: result.name,
		subject: result.subject,
		html,
		attachments: (result.attachments as TemplatePart[]).map(p => ({
			blobId: p.blobId, type: p.type || "application/octet-stream", name: p.name, size: p.size, disposition: "attachment"
		}))
	};
}

/**
 * The templates of this module that the user may use, by name
 */
export async function templates(): Promise<{id: EntityID, name: string}[]> {
	const ids = (await emailTemplateDS.query({
		filter: {module: {package: "community", name: "email"}},
		sort: [{property: "name", isAscending: true}]
	} as any)).ids;
	return (await emailTemplateDS.get(ids)).list.map(tpl => ({id: tpl.id, name: tpl.name}));
}
