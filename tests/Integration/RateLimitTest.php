<?php

use wedevstudios\quickforms\helpers\Compat;
use yii\base\InlineAction;
use yii\filters\RateLimiter;
use yii\filters\RateLimitInterface;
use yii\web\TooManyRequestsHttpException;

/**
 * Open item 4 of the plan: Yii's rate limiter under Craft 6's adapter, and the plugin's own counter that is used
 * instead.
 */
it('counts hits per key and window', function() {
    $key = 'test:' . bin2hex(random_bytes(4));
    expect(Compat::hits($key, 60))->toBe(0);
    foreach (range(1, 5) as $expected) {
        expect(Compat::countHit($key, 60))->toBe($expected);
    }
    expect(Compat::hits($key, 60))->toBe(5)
        ->and(Compat::hits("$key:other", 60))->toBe(0)
        // A window of another length counts on its own.
        ->and(Compat::countHit($key, 3600))->toBe(1);
});

it('runs Yii’s rate limiter filter in process, as the adapter keeps it', function() {
    $identity = new class() implements RateLimitInterface {
        public array $allowance = [2, 0];

        public function getRateLimit($request, $action): array
        {
            return [2, 60];
        }

        public function loadAllowance($request, $action): array
        {
            return $this->allowance;
        }

        public function saveAllowance($request, $action, $allowance, $timestamp): void
        {
            $this->allowance = [$allowance, $timestamp];
        }
    };
    $request = new craft\web\Request();
    $response = new craft\web\Response();
    $filter = new RateLimiter(['user' => $identity, 'request' => $request, 'response' => $response]);
    $controller = new yii\web\Controller('test', Craft::$app);
    $action = new InlineAction('index', $controller, 'actionIndex');

    $identity->allowance = [2, time()];
    expect($filter->beforeAction($action))->toBeTrue()
        ->and($filter->beforeAction($action))->toBeTrue()
        ->and(fn() => $filter->beforeAction($action))->toThrow(TooManyRequestsHttpException::class)
        ->and((string)$response->getHeaders()->get('X-Rate-Limit-Limit'))->toBe('2');
});
