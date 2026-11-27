<?php
declare(strict_types=1);

/**
 * Standalone check of Model/PrerenderGuard.php (no PHPUnit, no Magento needed): which requests
 * count as a prerender, and which matched actions may run for one. The method interfaces are
 * stand-in copies of Magento's own chain, in the real namespace, so `class_implements()` gives
 * the names it gives on a shop.
 *   php app/code/Storeframe/Rustpack/Test/Unit/Model/PrerenderGuardTest.php
 * Exit code 0 when every case passes, 1 otherwise.
 */

namespace Magento\Framework\App {
    interface ActionInterface
    {
    }
}

namespace Magento\Framework\App\Action {
    use Magento\Framework\App\ActionInterface;

    interface HttpHeadActionInterface extends ActionInterface
    {
    }

    interface HttpGetActionInterface extends HttpHeadActionInterface
    {
    }

    interface HttpPostActionInterface extends ActionInterface
    {
    }

    interface HttpPutActionInterface extends ActionInterface
    {
    }
}

namespace Storeframe\Rustpack\Test\Unit\Model\PrerenderGuardStandIn {
    use Magento\Framework\App\Action\HttpGetActionInterface;
    use Magento\Framework\App\Action\HttpHeadActionInterface;
    use Magento\Framework\App\Action\HttpPostActionInterface;
    use Magento\Framework\App\Action\HttpPutActionInterface;
    use Magento\Framework\App\ActionInterface;

    interface Unrelated
    {
    }

    class GetOnly implements HttpGetActionInterface, Unrelated
    {
    }

    class NoInterface implements ActionInterface
    {
    }

    class HeadOnly implements HttpHeadActionInterface
    {
    }

    /** The shape of sign-out. */
    class GetAndPost implements HttpGetActionInterface, HttpPostActionInterface
    {
    }

    class GetAndPut implements HttpGetActionInterface, HttpPutActionInterface
    {
    }

    class PostOnly implements HttpPostActionInterface
    {
    }

    /** A GET-only action that inherits its interface from a parent class. */
    class GetOnlyChild extends GetOnly
    {
    }
}

namespace {
    use Storeframe\Rustpack\Model\PrerenderGuard;
    use Storeframe\Rustpack\Test\Unit\Model\PrerenderGuardStandIn as S;

    require_once __DIR__ . '/../../../Model/PrerenderGuard.php';

    $failures = 0;
    $checks = 0;
    $check = static function (string $name, mixed $expected, mixed $actual) use (&$failures, &$checks): void {
        $checks++;
        if ($expected !== $actual) {
            $failures++;
            fwrite(STDERR, sprintf("FAIL %s\n  expected %s\n  actual   %s\n", $name, var_export($expected, true), var_export($actual, true)));
        }
    };

    $guard = new PrerenderGuard();

    // Which requests are a top-level prerender.
    $check('prerender + document', true, $guard->isPrerender('prefetch;prerender', 'document'));
    $check('prerender, dest header absent', true, $guard->isPrerender('prefetch;prerender', null));
    $check('prerender, dest header empty', true, $guard->isPrerender('prefetch;prerender', ''));
    $check('header case does not matter', true, $guard->isPrerender('Prefetch;Prerender', 'Document'));
    $check('prefetch alone', false, $guard->isPrerender('prefetch', 'document'));
    $check('dest empty (XHR inside a prepared page)', false, $guard->isPrerender('prefetch;prerender', 'empty'));
    $check('dest script', false, $guard->isPrerender('prefetch;prerender', 'script'));
    $check('dest iframe', false, $guard->isPrerender('prefetch;prerender', 'iframe'));
    $check('no purpose header', false, $guard->isPrerender(null, 'document'));
    $check('no header at all', false, $guard->isPrerender(null, null));
    $check('empty purpose header', false, $guard->isPrerender('', 'document'));

    // Which matched actions may run.
    $of = static fn(string $class): array => array_values(class_implements(new $class()) ?: []);
    $get = $of(S\GetOnly::class);
    $check('stand-in chain: a GET-only action names Get and Head', [true, true],
        [in_array(PrerenderGuard::GET, $get, true), in_array(PrerenderGuard::HEAD, $get, true)]);
    $check('GET-only, page, no message: runs', null, $guard->refusal($get, true, 0));
    $check('GET-only through a parent class: runs', null, $guard->refusal($of(S\GetOnlyChild::class), true, 0));
    $check('no method interface', 'not-get', $guard->refusal($of(S\NoInterface::class), true, 0));
    $check('no interface at all', 'not-get', $guard->refusal([], true, 0));
    $check('Head only', 'not-get', $guard->refusal($of(S\HeadOnly::class), true, 0));
    $check('GET + POST (the sign-out shape)', 'not-get-only', $guard->refusal($of(S\GetAndPost::class), true, 0));
    $check('GET + PUT', 'not-get-only', $guard->refusal($of(S\GetAndPut::class), true, 0));
    $check('POST only', 'not-get', $guard->refusal($of(S\PostOnly::class), true, 0));
    $check('no page layout', 'no-page', $guard->refusal($get, false, 0));
    $check('one pending message', 'message', $guard->refusal($get, true, 1));
    $check('several pending messages', 'message', $guard->refusal($get, true, 3));
    $check('the method comes before the page', 'not-get', $guard->refusal($of(S\PostOnly::class), false, 1));
    $check('the page comes before the message', 'no-page', $guard->refusal($get, false, 1));
    $check('a method interface of another namespace does not count as one', null,
        $guard->refusal(array_merge($get, ['Acme\Framework\App\Action\HttpPostActionInterface']), true, 0));

    echo $checks - $failures . " of $checks checks passed\n";
    exit($failures === 0 ? 0 : 1);
}
