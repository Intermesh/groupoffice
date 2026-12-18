/**
 * Runs the job in the Document Builder script for the user's AI assistant, after the runner of the editor type
 * (plugin/assistant/runner.js, runner-cell.js or runner-slide.js), which BuilderJob.php names in "goAssistantRunner".
 *
 * "goAssistantJob" holds the job: data, never code. Lines that start with "builder." are commands of the Document Builder
 * itself, not JavaScript, so GroupOffice puts them between the parts of the script and none may be in these files.
 */
var goAssistantResult;
try {
	goAssistantResult = JSON.parse(goAssistantRunner(goAssistantJob));
} catch (e) {
	goAssistantResult = {ok: false, applied: 0, error: String(e)};
}
