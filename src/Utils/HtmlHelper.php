<?php

namespace Amber\Utils;

use Confur\Config\Constants;

if (!class_exists('HtmlHelper')) {
    /**
     * HTML helper utilities
     */
    class HtmlHelper
    {
        /**
         * Generate PDF link
         *
         * The link opens the PDF in a new tab. It deliberately carries no
         * download attribute: browsers honour that only for same-origin URLs,
         * so a PDF on this site was saved instead of opened (losing any
         * #page= fragment) while one on another site opened in a tab.
         *
         * Given a page, the link opens the PDF at that page: the URL gets a
         * #page=N fragment, replacing any fragment it already had.
         *
         * @param string $url PDF URL
         * @param string $content Link content
         * @param int|null $page Page to open the PDF at; null or less than 1 for none
         * @return string Rendered HTML
         */
        public static function generatePdfLink(string $url, string $content, ?int $page = null): string
        {
            if ($page !== null && $page > 0) {
                $url = explode('#', $url, 2)[0] . '#page=' . $page;
            }

            return sprintf(
                '<a href="%s" type="application/pdf" target="_blank" rel="noreferrer noopener">%s</a>',
                esc_attr($url),
                $content
            );
        }

        /**
         * Create generic link
         *
         * @param string $href Link href
         * @param string $class CSS class
         * @param string|null $content Link content
         * @return string Rendered HTML
         */
        public static function createLink(string $href, string $class = '', ?string $content = null): string
        {
            return sprintf(
                '<a target="_blank" rel="noreferrer noopener" class="%s" href="%s">%s</a>',
                $class,
                $href,
                $content
            );
        }

        /**
         * Create email mailto address
         *
         * @param string $address Email address
         * @param string|null $subject Email subject
         * @return string Email mailto URL
         */
        public static function createEmailToAddress(string $address, ?string $subject = null): string
        {
            if (!empty($subject)) {
                $address = $address . '?subject=' . $subject;
            }

            return 'mailto:' . $address;
        }

        /**
         * Create email anchor
         *
         * @param string $address Email address
         * @param string|null $subject Email subject
         * @param string|null $content Link content
         * @return string Rendered HTML
         */
        public static function createEmailAnchor(string $address, ?string $subject = null, ?string $content = null): string
        {
            $target = self::createEmailToAddress($address, $subject);

            return sprintf(
                '<a href="%s">%s</a>',
                esc_attr($target),
                $content
            );
        }

        /**
         * Create phone tel address
         *
         * @param string $number Phone number
         * @return string Phone tel URL
         */
        public static function createPhoneToAddress(string $number): string
        {
            return 'tel:' . $number;
        }

        /**
         * Create meeting link
         *
         * @param string $slug Meeting slug
         * @return string Meeting URL
         */
        public static function createMeetingLink(string $slug): string
        {
            return '/meetings/?meeting=' . $slug;
        }
    }
}
