/**
 * Puts the result of the job in a sheet of its own, which the script then saves as CSV: a spreadsheet can't be saved as
 * text. See BuilderJob.php. The changed file is saved before this.
 *
 * A cell holds at most 32767 characters, so the JSON is split over the rows of the first column. Each part starts with
 * "#", so the spreadsheet never reads a part as a number or a formula.
 */
Api.AddSheet("goAssistantResult");
var goAssistantSheet = Api.GetSheet("goAssistantResult");
goAssistantSheet.SetActive();
var goAssistantOutput = JSON.stringify(goAssistantResult);
for (var goAssistantRow = 0; goAssistantRow * 30000 < goAssistantOutput.length; goAssistantRow++) {
	goAssistantSheet.GetRangeByNumber(goAssistantRow, 0).SetValue("#" + goAssistantOutput.substr(goAssistantRow * 30000, 30000));
}
