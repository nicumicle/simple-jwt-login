<?php

namespace SimpleJWTLogin\Cli;

use WP_CLI\Completions;

/**
 * Tab completion for the wp jwt commands.
 */
class CompletionCommand extends AbstractCommand
{
    /**
     * Bash completion: wp jwt lines are completed by this plugin, the rest by WP-CLI.
     * WP-CLI's own completion does not load WordPress, so it does not know plugin commands.
     */
    const BASH_SCRIPT = <<<'BASH'
_wp_complete() {
    local OLD_IFS="$IFS"
    local cur=${COMP_WORDS[COMP_CWORD]}
    local opts
    IFS=$'\n'
    if [[ "$COMP_LINE" =~ ^wp[[:space:]]+jwt([[:space:]]|$) ]]; then
        opts="$(wp jwt completion --line="$COMP_LINE" --point="$COMP_POINT" 2>/dev/null)"
    else
        opts="$(wp cli completions --line="$COMP_LINE" --point="$COMP_POINT" 2>/dev/null)"
    fi
    if [[ "$opts" =~ \<file\>\s* || "$opts" = "" ]]; then
        COMPREPLY=( $(compgen -f -- "$cur") )
    else
        COMPREPLY=( ${opts[*]} )
    fi
    IFS="$OLD_IFS"
    return 0
}
complete -o nospace -F _wp_complete wp
BASH;

    /**
     * Print a shell script that adds tab completion of the wp jwt commands and options, or the
     * suggestions for a command line (used by that script).
     *
     * Add it to your shell, in a WordPress directory so `wp jwt` works:
     *
     *     wp jwt completion > ~/.wp-jwt-completion.bash
     *     echo 'source ~/.wp-jwt-completion.bash' >> ~/.bashrc
     *
     * It replaces WP-CLI's wp-completion.bash and still completes the other wp commands.
     *
     * ## OPTIONS
     *
     * [--shell=<shell>]
     * : bash or zsh.
     * ---
     * default: bash
     * options:
     *   - bash
     *   - zsh
     * ---
     *
     * [--line=<line>]
     * : Print the suggestions for this command line instead.
     *
     * [--point=<point>]
     * : Cursor position in --line. Default: the end of the line.
     *
     * ## EXAMPLES
     *
     *     wp jwt completion >> ~/.bashrc
     *     wp jwt completion --shell=zsh >> ~/.zshrc
     *     wp jwt completion --line="wp jwt key r"
     *
     * @param array $args
     * @param array $assocArgs
     * @return void
     */
    public function __invoke(array $args, array $assocArgs)
    {
        $this->rejectPositionalArgs($args);
        if (isset($assocArgs['line'])) {
            $line = (string) $assocArgs['line'];
            $point = isset($assocArgs['point']) ? max(0, (int) $assocArgs['point']) : strlen($line);
            $this->renderCompletions(substr($line, 0, $point));
            return;
        }
        $shell = isset($assocArgs['shell']) ? $assocArgs['shell'] : 'bash';
        if ($shell === 'zsh') {
            // zsh runs bash completion functions through bashcompinit.
            \WP_CLI::line('autoload -U +X bashcompinit && bashcompinit');
        }
        \WP_CLI::line(self::BASH_SCRIPT);
    }

    /**
     * @param string $line
     * @return void
     */
    protected function renderCompletions($line)
    {
        (new Completions($line))->render();
    }
}
