<?php

declare(strict_types=1);

namespace Amber\Core;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use Psr\Container\ContainerInterface;
use RuntimeException;
use Unity\Core\Interfaces\Configuration;
use Unity\Core\Interfaces\PostTypes as UnityPostTypes;
use Unity\Groups\Interfaces\Group;
use Unity\IntergroupMeetings\Interfaces\IntergroupMeeting;
use Unity\Meetings\Interfaces\Meeting;
use Unity\Members\Interfaces\Member;
use Unity\Positions\Interfaces\Position;
use Unity\PrivacyPolicies\Interfaces\PrivacyPolicy;

/**
 * The post type each of Unity's models is stored as.
 *
 * Unity's own PostTypes where the site has it. A site on an older Unity or
 * tsml-for-unity has the same names in Unity's configuration, and a name
 * missing there stops Amber as it starts, with a notice saying which. Left to
 * run, it would hook its screens to a post type with no name.
 *
 * Once every site has Unity's, this can go and its methods be asked of that.
 */
final readonly class PostTypes
{
    public function __construct(
        private string $member,
        private string $position,
        private string $meeting,
        private string $group,
        private string $intergroupMeeting,
        private string $privacyPolicy,
    ) {
    }

    public static function from(ContainerInterface $container): self
    {
        if ($container->has(UnityPostTypes::class)) {
            /** @var UnityPostTypes $postTypes */
            $postTypes = $container->get(UnityPostTypes::class);

            return new self(
                member: $postTypes->member(),
                position: $postTypes->position(),
                meeting: $postTypes->meeting(),
                group: $postTypes->group(),
                intergroupMeeting: $postTypes->intergroupMeeting(),
                privacyPolicy: $postTypes->privacyPolicy(),
            );
        }

        /** @var Configuration $configuration */
        $configuration = $container->get(Configuration::class);

        return new self(
            member: self::configured($configuration, Member::class),
            position: self::configured($configuration, Position::class),
            meeting: self::configured($configuration, Meeting::class),
            group: self::configured($configuration, Group::class),
            intergroupMeeting: self::configured($configuration, IntergroupMeeting::class),
            privacyPolicy: self::configured($configuration, PrivacyPolicy::class),
        );
    }

    /** @param class-string $model */
    private static function configured(Configuration $configuration, string $model): string
    {
        $postType = $configuration->getConfig($model)['POST_TYPE'] ?? null;

        if (!is_string($postType) || $postType === '') {
            throw new RuntimeException("Nothing says which post type {$model} is stored as.");
        }

        return $postType;
    }

    public function member(): string
    {
        return $this->member;
    }

    public function position(): string
    {
        return $this->position;
    }

    public function meeting(): string
    {
        return $this->meeting;
    }

    public function group(): string
    {
        return $this->group;
    }

    public function intergroupMeeting(): string
    {
        return $this->intergroupMeeting;
    }

    public function privacyPolicy(): string
    {
        return $this->privacyPolicy;
    }
}
