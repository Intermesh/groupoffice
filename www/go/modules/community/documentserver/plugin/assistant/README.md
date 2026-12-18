# GroupOffice assistant plugin

Background plugin of the document editor. It makes the changes and comments of the user's AI assistant in the
document that the user has open, see `model/DocumentAgentJob.php`.

`runner.js` does the job. The Document Builder runs the same code for documents that nobody has open, see
`agent/BuilderJob.php`.

`plugins.js` is the plugin library of ONLYOFFICE Docs (`sdkjs-plugins/v1/plugins.js`), unmodified. It's licensed under
the GNU Affero General Public License version 3, see the notice at the top of the file. Euro-Office doesn't serve this
file, so it's included here.
