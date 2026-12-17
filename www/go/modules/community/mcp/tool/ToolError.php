<?php

namespace go\modules\community\mcp\tool;

/**
 * A tool couldn't do what was asked, for example because of an invalid argument or a missing permission
 *
 * The message is returned to the model as a tool result with "isError", so it can correct its call. Don't put
 * information in it that the user may not see.
 */
class ToolError extends \Exception
{
}
