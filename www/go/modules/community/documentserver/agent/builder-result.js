/**
 * Replaces the document by the result of the job, which the script then saves as text: the only way a script of the
 * Document Builder can return data. See BuilderJob.php.
 */
var goAssistantDoc = Api.GetDocument();
goAssistantDoc.SetTrackRevisions(false);
goAssistantDoc.RemoveAllElements();
var goAssistantOutput = Api.CreateParagraph();
goAssistantOutput.AddText(JSON.stringify(goAssistantResult));
goAssistantDoc.Push(goAssistantOutput);
