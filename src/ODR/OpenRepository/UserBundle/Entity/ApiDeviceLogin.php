<?php

/**
 * Open Data Repository Data Publisher
 * ApiDeviceLogin Entity
 *
 * One "approve in the browser" login for an API client such as an AI agent (the OAuth device
 * flow, RFC 8628).  The client asks for a login and gets a secret device code plus a short user
 * code; the person opens the approval page, logged in to the site as usual, and allows it; the
 * client then trades the device code for a JWT and a refresh token.  The password never passes
 * through the client.  Only a hash of the device code is stored.  Rows last ten minutes.
 */

namespace ODR\OpenRepository\UserBundle\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * @ORM\Entity
 * @ORM\Table(name="api_device_logins", indexes={@ORM\Index(name="idx_api_device_logins_user_code", columns={"user_code"})})
 */
class ApiDeviceLogin
{
    const STATUS_PENDING = 'pending';
    const STATUS_APPROVED = 'approved';
    const STATUS_DENIED = 'denied';

    /** @ORM\Id @ORM\Column(type="integer") @ORM\GeneratedValue(strategy="AUTO") */
    private ?int $id = null;

    /**
     * SHA-256 of the device code, hex.
     * @ORM\Column(name="device_code_hash", type="string", length=64, unique=true)
     */
    private string $deviceCodeHash;

    /**
     * Shown to the person, e.g. BCDF-GHJK.
     * @ORM\Column(name="user_code", type="string", length=9)
     */
    private string $userCode;

    /**
     * What the client calls itself, shown on the approval page.
     * @ORM\Column(name="client_name", type="string", length=100, nullable=true)
     */
    private ?string $clientName = null;

    /** @ORM\Column(name="status", type="string", length=10) */
    private string $status = self::STATUS_PENDING;

    /**
     * The approving user's id.
     * @ORM\Column(name="user_id", type="integer", nullable=true)
     */
    private ?int $userId = null;

    /** @ORM\Column(name="created", type="datetime_immutable") */
    private \DateTimeImmutable $created;

    /** @ORM\Column(name="expires", type="datetime_immutable") */
    private \DateTimeImmutable $expires;

    /** @ORM\Column(name="last_poll", type="datetime_immutable", nullable=true) */
    private ?\DateTimeImmutable $lastPoll = null;

    public function __construct(string $device_code_hash, string $user_code, ?string $client_name, int $lifetime)
    {
        $this->deviceCodeHash = $device_code_hash;
        $this->userCode = $user_code;
        $this->clientName = $client_name;
        $this->created = new \DateTimeImmutable();
        $this->expires = $this->created->modify('+' . $lifetime . ' seconds');
    }

    public function getId(): ?int { return $this->id; }
    public function getUserCode(): string { return $this->userCode; }
    public function getClientName(): ?string { return $this->clientName; }
    public function getStatus(): string { return $this->status; }
    public function getUserId(): ?int { return $this->userId; }
    public function getExpires(): \DateTimeImmutable { return $this->expires; }
    public function getLastPoll(): ?\DateTimeImmutable { return $this->lastPoll; }

    public function isExpired(): bool
    {
        return $this->expires <= new \DateTimeImmutable();
    }

    public function approve(int $user_id): void
    {
        $this->status = self::STATUS_APPROVED;
        $this->userId = $user_id;
    }

    public function deny(): void
    {
        $this->status = self::STATUS_DENIED;
    }

    public function setLastPoll(\DateTimeImmutable $when): void
    {
        $this->lastPoll = $when;
    }
}
