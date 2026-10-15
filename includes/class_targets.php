<?php
namespace SmoothBundle\CWVReports;
defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages are escaped at the admin output boundary.

/** The browser submits a site-local content identifier, never an audit URL. */
class Targets {
    public static function resolve( string $target, ?string $website_url = null ): array {
        if ( 'home' === $target ) {
            return [ 'id' => 'home', 'label' => __( 'Homepage', 'smooth-cwv-reports' ), 'url' => Settings::test_url( home_url( '/' ), $website_url ) ];
        }
        if ( ! preg_match( '/^post:([1-9][0-9]*)$/D', $target, $match ) ) { self::invalid(); }
        $post = get_post( (int) $match[1] );
        if ( ! $post || 'publish' !== $post->post_status || 'attachment' === $post->post_type || '' !== $post->post_password || ! is_post_publicly_viewable( $post ) ) { self::invalid(); }
        return [
            'id' => 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === $post->ID ? 'home' : 'post:' . $post->ID,
            'label' => wp_strip_all_tags( get_the_title( $post ) ) ?: __( '(Untitled)', 'smooth-cwv-reports' ),
            'url' => Settings::test_url( (string) get_permalink( $post ), $website_url ),
        ];
    }

    public static function types(): array {
        return array_filter( get_post_types( [], 'objects' ), static fn( $type ) => 'attachment' !== $type->name && is_post_type_viewable( $type ) );
    }

    private static function invalid(): void {
        throw new \RuntimeException( __( 'Select a published page from the suggestions. It must belong to this WordPress site and be publicly accessible.', 'smooth-cwv-reports' ) );
    }

    /** Migrate old settings/jobs only when a URL is an exact current permalink. */
    public static function from_url( string $url ): string {
        try {
            $url = Settings::test_url( $url );
            if ( untrailingslashit( $url ) === untrailingslashit( Settings::website_url() ) ) { return 'home'; }
            $id = url_to_postid( Settings::map_url( $url, Settings::website_url(), home_url( '/' ) ) );
            if ( $id ) {
                $item = self::resolve( 'post:' . $id );
                if ( untrailingslashit( $item['url'] ) === untrailingslashit( $url ) ) { return $item['id']; }
            }
        } catch ( \RuntimeException $error ) { /* An old URL must not bypass content selection. */ }
        return '';
    }

    public static function search( string $term ): array {
        $term = sanitize_text_field( $term );
        $items = [ self::resolve( 'home' ) ];
        if ( preg_match( '#^https?://#i', $term ) ) {
            $target = self::from_url( $term );
            return $target ? [ self::resolve( $target ) ] : [];
        }
        $types = array_values( array_filter( get_post_types( [], 'objects' ), static function ( $type ) {
            return 'attachment' !== $type->name && is_post_type_viewable( $type );
        } ) );
        if ( ! $types ) { return $items; }
        $query = new \WP_Query( [
            'post_type' => array_map( static fn( $type ) => $type->name, $types ),
            'post_status' => 'publish', 'has_password' => false,
            's' => $term, 'search_columns' => [ 'post_title' ], 'posts_per_page' => 10, 'no_found_rows' => true,
            'orderby' => '' === $term ? 'modified' : 'relevance', 'order' => 'DESC',
            'ignore_sticky_posts' => true,
        ] );
        foreach ( $query->posts as $post ) {
            try { $items[] = self::resolve( 'post:' . $post->ID ); }
            catch ( \RuntimeException $error ) { /* A permalink filter may point outside the site. */ }
        }
        // Keep the homepage discoverable when opening the picker; avoid irrelevant matches on search.
        if ( '' !== $term && false === stripos( $items[0]['label'] . ' ' . $items[0]['url'], $term ) ) { array_shift( $items ); }
        return $items;
    }
}
