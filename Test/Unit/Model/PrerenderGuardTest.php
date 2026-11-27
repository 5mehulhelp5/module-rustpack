<?php
declare(strict_types=1);

namespace Storeframe\Rustpack\Test\Unit\Model;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpHeadActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Action\HttpPutActionInterface;
use Magento\Framework\App\ActionInterface;
use PHPUnit\Framework\TestCase;
use Storeframe\Rustpack\Model\PrerenderGuard;
use Storeframe\Rustpack\Test\Unit\Model\Fixture\GetOnlyAction;

/**
 * Model/PrerenderGuard.php: which requests count as a prerender, and which matched actions may run
 * for one. The actions implement Magento's real method interfaces, so `class_implements()` gives the
 * names it gives on a shop.
 */
class PrerenderGuardTest extends TestCase
{
    /**
     * `class_implements()` of an action, as the observer hands it over.
     *
     * @param object $action
     * @return string[]
     */
    private static function of(object $action): array
    {
        return array_values(class_implements($action) ?: []);
    }

    public function testWhichRequestsArePrerenders(): void
    {
        $guard = new PrerenderGuard();
        self::assertTrue($guard->isPrerender('prefetch;prerender', 'document'), 'prerender + document');
        self::assertTrue($guard->isPrerender('prefetch;prerender', null), 'prerender, dest header absent');
        self::assertTrue($guard->isPrerender('prefetch;prerender', ''), 'prerender, dest header empty');
        self::assertTrue($guard->isPrerender('Prefetch;Prerender', 'Document'), 'header case does not matter');
        self::assertFalse($guard->isPrerender('prefetch', 'document'), 'prefetch alone');
        self::assertFalse(
            $guard->isPrerender('prefetch;prerender', 'empty'),
            'dest empty (XHR inside a prepared page)'
        );
        self::assertFalse($guard->isPrerender('prefetch;prerender', 'script'), 'dest script');
        self::assertFalse($guard->isPrerender('prefetch;prerender', 'iframe'), 'dest iframe');
        self::assertFalse($guard->isPrerender(null, 'document'), 'no purpose header');
        self::assertFalse($guard->isPrerender(null, null), 'no header at all');
        self::assertFalse($guard->isPrerender('', 'document'), 'empty purpose header');
    }

    public function testWhichMatchedActionsMayRun(): void
    {
        $guard = new PrerenderGuard();
        // bare actions: only their interfaces count
        $getOnly = new GetOnlyAction();
        $getOnlyChild = new class extends GetOnlyAction {
        };
        $noInterface = new class implements ActionInterface {
            public function execute()
            {
                return null;
            }
        };
        $headOnly = new class implements HttpHeadActionInterface {
            public function execute()
            {
                return null;
            }
        };
        // the shape of sign-out
        $getAndPost = new class implements HttpGetActionInterface, HttpPostActionInterface {
            public function execute()
            {
                return null;
            }
        };
        $getAndPut = new class implements HttpGetActionInterface, HttpPutActionInterface {
            public function execute()
            {
                return null;
            }
        };
        $postOnly = new class implements HttpPostActionInterface {
            public function execute()
            {
                return null;
            }
        };
        $get = self::of($getOnly);

        self::assertSame(
            [true, true],
            [in_array(PrerenderGuard::GET, $get, true), in_array(PrerenderGuard::HEAD, $get, true)],
            'stand-in chain: a GET-only action names Get and Head'
        );
        self::assertNull($guard->refusal($get, true, 0), 'GET-only, page, no message: runs');
        self::assertNull($guard->refusal(self::of($getOnlyChild), true, 0), 'GET-only through a parent class: runs');
        self::assertSame('not-get', $guard->refusal(self::of($noInterface), true, 0), 'no method interface');
        self::assertSame('not-get', $guard->refusal([], true, 0), 'no interface at all');
        self::assertSame('not-get', $guard->refusal(self::of($headOnly), true, 0), 'Head only');
        self::assertSame(
            'not-get-only',
            $guard->refusal(self::of($getAndPost), true, 0),
            'GET + POST (the sign-out shape)'
        );
        self::assertSame('not-get-only', $guard->refusal(self::of($getAndPut), true, 0), 'GET + PUT');
        self::assertSame('not-get', $guard->refusal(self::of($postOnly), true, 0), 'POST only');
        self::assertSame('no-page', $guard->refusal($get, false, 0), 'no page layout');
        self::assertSame('message', $guard->refusal($get, true, 1), 'one pending message');
        self::assertSame('message', $guard->refusal($get, true, 3), 'several pending messages');
        self::assertSame(
            'not-get',
            $guard->refusal(self::of($postOnly), false, 1),
            'the method comes before the page'
        );
        self::assertSame('no-page', $guard->refusal($get, false, 1), 'the page comes before the message');
        self::assertNull(
            $guard->refusal(array_merge($get, ['Acme\Framework\App\Action\HttpPostActionInterface']), true, 0),
            'a method interface of another namespace does not count as one'
        );
    }
}
