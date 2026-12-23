<?php

declare(strict_types=1);

namespace Amber\Tests\Unit\Core;

use Amber\Core\PostTypes;
use Unity\Core\Interfaces\Configuration;
use Unity\Core\Interfaces\PostTypes as UnityPostTypes;
use Unity\Core\UnityConfiguration;
use Unity\Groups\Interfaces\Group;
use Unity\IntergroupMeetings\Interfaces\IntergroupMeeting;
use Unity\Meetings\Interfaces\Meeting;
use Unity\Members\Interfaces\Member;
use Unity\Positions\Interfaces\Position;
use Unity\PrivacyPolicies\Interfaces\PrivacyPolicy;
use Unity\Testing\Doubles\FakeContainer;
use Unity\Testing\Doubles\PostTypesStub;

covers(PostTypes::class);

beforeEach(function () {
    $this->configured = [
        Member::class => 'member-type',
        Position::class => 'position-type',
        Meeting::class => 'meeting-type',
        Group::class => 'group-type',
        IntergroupMeeting::class => 'intergroup-meeting-type',
        PrivacyPolicy::class => 'privacy-policy-type',
    ];

    /** Unity's configuration, as an older tsml-for-unity fills it in. */
    $this->configuration = static function (array $postTypes): UnityConfiguration {
        $configuration = new UnityConfiguration();
        foreach ($postTypes as $model => $postType) {
            $configuration->setConfig($model, ['POST_TYPE' => $postType]);
        }

        return $configuration;
    };

    $this->names = static fn (PostTypes $postTypes): array => [
        $postTypes->member(),
        $postTypes->position(),
        $postTypes->meeting(),
        $postTypes->group(),
        $postTypes->intergroupMeeting(),
        $postTypes->privacyPolicy(),
    ];
});

it('asks Unity when Unity can say, whatever the configuration holds', function () {
    $container = new FakeContainer([
        UnityPostTypes::class => new PostTypesStub('m', 'p', 'mt', 'g', 'im', 'pp'),
        Configuration::class => ($this->configuration)($this->configured),
    ]);

    expect(($this->names)(PostTypes::from($container)))->toBe(['m', 'p', 'mt', 'g', 'im', 'pp']);
});

it('reads the configuration on a site whose Unity cannot say', function () {
    $container = new FakeContainer([Configuration::class => ($this->configuration)($this->configured)]);

    expect(($this->names)(PostTypes::from($container)))->toBe(array_values($this->configured));
});

it('refuses to start without a post type, and names the model', function (mixed $missing) {
    $container = new FakeContainer([
        Configuration::class => ($this->configuration)([Position::class => $missing] + $this->configured),
    ]);

    expect(static fn () => PostTypes::from($container))
        ->toThrow(\RuntimeException::class, 'Nothing says which post type ' . Position::class . ' is stored as.');
})->with(['not there' => null, 'empty' => '', 'not text' => 7]);
