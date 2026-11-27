<?php
declare(strict_types=1);

namespace Storeframe\Rustpack\Model;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpHeadActionInterface;

/**
 * The rule for a request the browser marks as a prerender (a page prepared before anyone asked
 * for it). It only compares interface names and counts, so it is tested as it stands. Every doubt
 * is a refusal; the browser then loads the page the normal way on the click.
 */
class PrerenderGuard
{
    public const GET = HttpGetActionInterface::class;
    /** Magento's GET interface extends this one, so every GET action also carries it. */
    public const HEAD = HttpHeadActionInterface::class;
    private const METHOD = '#^Magento\\\\Framework\\\\App\\\\Action\\\\Http[A-Za-z]+ActionInterface\z#';

    /**
     * A top-level page request made to prerender.
     *
     * Requests from inside a prerendered page (XHR, script, frame) are not.
     *
     * @param string|null $purpose
     * @param string|null $dest
     * @return bool
     */
    public function isPrerender(?string $purpose, ?string $dest): bool
    {
        return $purpose !== null && stripos($purpose, 'prerender') !== false
            && ($dest === null || $dest === '' || strtolower($dest) === 'document');
    }

    /**
     * The reason word for refusing a prerender request, or null to let it run.
     *
     * @param string[] $interfaces class_implements() of the matched action
     * @param bool $pageLayout
     * @param int $pendingMessages one-time messages that wait in the session; sticky ones are not counted
     *     (Model/PrerenderMessages)
     * @return string|null null: let it run; otherwise the fixed reason word
     */
    public function refusal(array $interfaces, bool $pageLayout, int $pendingMessages): ?string
    {
        $methods = array_values(preg_grep(self::METHOD, $interfaces) ?: []);
        if (!in_array(self::GET, $methods, true)) {
            return 'not-get';
        }
        if (array_diff($methods, [self::GET, self::HEAD]) !== []) {
            return 'not-get-only';
        }
        if (!$pageLayout) {
            return 'no-page';
        }
        return $pendingMessages > 0 ? 'message' : null;
    }
}
