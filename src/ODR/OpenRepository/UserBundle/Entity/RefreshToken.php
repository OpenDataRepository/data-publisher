<?php

/**
 * Open Data Repository Data Publisher
 * RefreshToken Entity
 *
 * A long-lived API refresh token (gesdinet/jwt-refresh-token-bundle).  An API client trades one
 * at POST /api/v5/token/refresh for a new JWT instead of sending the user's password again.
 * Only a hash of each token is stored (hash_tokens in config.yml), so a copy of this table
 * can't be used to refresh.
 */

namespace ODR\OpenRepository\UserBundle\Entity;

use Doctrine\ORM\Mapping as ORM;
use Gesdinet\JWTRefreshTokenBundle\Entity\RefreshToken as BaseRefreshToken;

/**
 * @ORM\Entity(repositoryClass="Gesdinet\JWTRefreshTokenBundle\Entity\RefreshTokenRepository")
 * @ORM\Table(name="refresh_tokens")
 */
class RefreshToken extends BaseRefreshToken
{
}
