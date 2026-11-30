<?php

namespace SimpleJWTLogin\Cli;

use Exception;
use SimpleJWTLogin\Repositories\RefreshToken\RefreshTokenRepository;
use SimpleJWTLogin\Repositories\RefreshToken\Repository;

/**
 * Inspect refresh tokens.
 */
class RefreshTokenCommand extends AbstractCommand
{
    /**
     * List a user's refresh tokens that have not expired. Token values are never shown.
     *
     * JWTs are not stored, so they can not be listed: `wp jwt revoke-all <user>` revokes both.
     *
     * ## OPTIONS
     *
     * <user>
     * : User ID, login or email.
     *
     * [--fields=<fields>]
     * : Comma separated fields to show.
     *
     * [--format=<format>]
     * : table, csv, json, yaml or count. Default: table.
     *
     * ## EXAMPLES
     *
     *     wp jwt refresh-token list admin
     *     wp jwt refresh-token list admin --format=count
     *
     * @subcommand list
     *
     * @param array $args
     * @param array $assocArgs
     * @return void
     */
    public function listTokens(array $args, array $assocArgs)
    {
        try {
            $user = $this->findUser(isset($args[0]) ? $args[0] : '');
        } catch (Exception $exception) {
            \WP_CLI::error($exception->getMessage());
            return;
        }
        $userId = (int) $this->createWordPressData()->getUserProperty($user, 'ID');
        $items = array();
        foreach ($this->createRefreshTokenRepository()->findActiveByUserId($userId) as $row) {
            $row = (array) $row;
            $items[] = array(
                'id'         => isset($row['id']) ? $row['id'] : '',
                'created_at' => isset($row['created_at']) ? $row['created_at'] : '',
                'expires_at' => isset($row['expires_at']) ? $row['expires_at'] : '',
            );
        }
        $this->outputItems($items, $assocArgs, array('id', 'created_at', 'expires_at'));
    }

    /**
     * @return Repository
     */
    protected function createRefreshTokenRepository()
    {
        global $wpdb;

        return new RefreshTokenRepository($wpdb);
    }
}
