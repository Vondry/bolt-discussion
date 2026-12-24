<?php

declare(strict_types=1);

namespace Bolt\Discussion\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Ties the public API to the discussions that templates really print: the list URL in the page
 * carries a signature, and the API answers only for a reference with a valid one.
 *
 * It does not expire. Whoever has seen a discussion can keep using its URL, which is fine here:
 * the goal is to keep out invented and guessed references.
 */
final readonly class ReferenceSigner
{
    public const PARAMETER = 'sig';

    public function __construct(
        #[Autowire(param: 'kernel.secret')]
        private string $secret,
    ) {
    }

    public function sign(string $reference, bool $closed = false): string
    {
        $data = 'bolt-discussion|' . ($closed ? 'closed' : 'open') . '|' . $reference;

        return mb_substr(hash_hmac('sha256', $data, $this->secret), 0, 32);
    }

    /**
     * Whether $signature belongs to an open (true) or closed (false) discussion, or null if it
     * is not valid for this reference.
     */
    public function isOpen(string $reference, string $signature): ?bool
    {
        return match (true) {
            hash_equals($this->sign($reference), $signature) => true,
            hash_equals($this->sign($reference, closed: true), $signature) => false,
            default => null,
        };
    }
}
