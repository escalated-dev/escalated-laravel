<?php

namespace Escalated\Laravel\Mcp;

/**
 * A tool call that could not be carried out (a ticket the agent cannot see,
 * a setting that is off, a refused status change). Answered as a tool result
 * with isError: true and this message, which the model reads.
 */
class ToolException extends \RuntimeException {}
