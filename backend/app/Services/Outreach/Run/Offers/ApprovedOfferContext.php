<?php

namespace App\Services\Outreach\Run\Offers;

use App\Services\Outreach\Core\CanonicalJson;
use App\Services\UltronStudio\StudioMessageTemplates;

/** A server-issued, exact-content exception. HTTP input can never construct this object. */
final readonly class ApprovedOfferContext
{
    private function __construct(public string $uuid, public string $contentHash, private array $content) {}

    public static function resolve(ApprovedOfferAuthorization $authority, string $channel, string $purpose, array $raw): ?self
    {
        $claims = $authority->approvedClaimsForContent($channel, $purpose, $raw);

        return $claims === null ? null : new self($claims['uuid'], $claims['contentHash'], $claims['content']);
    }

    public function accepts(array $raw): bool
    {
        foreach (['buttons', 'examples', 'footer', 'header'] as $optional) {
            if (array_key_exists($optional, $raw) && ($raw[$optional] === null || $raw[$optional] === [])) {
                unset($raw[$optional]);
            }
        }

        return hash_equals($this->contentHash, CanonicalJson::hash($raw));
    }

    public function bodyViolations(string $body): array
    {
        $violations = StudioMessageTemplates::restrictionViolations($body);

        return $body === ($this->content['bodyPreview'] ?? null)
            ? array_values(array_diff($violations, [StudioMessageTemplates::R02_DISCOUNT])) : $violations;
    }

    /** Only first_name is variable, and its value remains subject to every global restriction. */
    public function permitsRendered(string $body, array $parameters): bool
    {
        if (count($parameters) !== 1 || ! is_string($parameters[0]) || preg_match('/[\p{C}]/u', $parameters[0]) !== 0 || StudioMessageTemplates::restrictionViolations($parameters[0]) !== []) {
            return false;
        }
        $expected = str_replace('{{1}}', $parameters[0], (string) ($this->content['bodyPreview'] ?? ''));

        return hash_equals($expected, $body) && array_values(array_diff(StudioMessageTemplates::restrictionViolations($body), [StudioMessageTemplates::R02_DISCOUNT])) === [];
    }
}
