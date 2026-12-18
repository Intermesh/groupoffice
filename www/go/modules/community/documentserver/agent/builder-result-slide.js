/**
 * Replaces the slides by one slide with the result of the job, which the script then saves as a presentation that
 * GroupOffice reads: a presentation can't be saved as text. See BuilderJob.php. The changed file is saved before this.
 */
var goAssistantPresentation = Api.GetPresentation();
goAssistantPresentation.RemoveSlides(0, goAssistantPresentation.GetSlidesCount());
var goAssistantSlide = Api.CreateSlide();
var goAssistantShape = Api.CreateShape("rect", 6000000, 1200000, Api.CreateNoFill(), Api.CreateStroke(0, Api.CreateNoFill()));
goAssistantShape.GetDocContent().GetElement(0).AddText(JSON.stringify(goAssistantResult));
goAssistantSlide.AddObject(goAssistantShape);
goAssistantPresentation.AddSlide(goAssistantSlide);
