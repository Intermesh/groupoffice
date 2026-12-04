/**
 * Runs the job in the Document Builder script for the user's AI assistant, after runner.js. See BuilderJob.php.
 *
 * "goAssistantJob" holds the job: data, never code. Lines that start with "builder." are commands of the Document Builder
 * itself, not JavaScript, so GroupOffice puts them between the parts of the script and none may be in these files.
 */
var goAssistantResult;
try {
	goAssistantResult = JSON.parse(goAssistantRunJob(goAssistantJob));
} catch (e) {
	goAssistantResult = {ok: false, applied: 0, error: String(e)};
}
