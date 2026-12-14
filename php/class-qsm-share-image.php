<?php
/**
 * Generates the "shared result" image used as og:image when a quiz result is shared.
 *
 * Facebook builds its preview from the Open Graph tags of the shared URL, so the
 * message a respondent shares (the quiz's "Facebook Sharing Text" with the result
 * variables filled in) is drawn on a 1200x630 PNG that is stored in the uploads
 * folder and referenced from og:image.
 *
 * @package QSM
 * @since   11.3.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class QSM_Share_Image {

	const WIDTH  = 1200;
	const HEIGHT = 630;

	/**
	 * Whether the server can draw the image.
	 *
	 * @return bool
	 */
	public static function is_supported() {
		return function_exists( 'imagecreatetruecolor' ) && function_exists( 'imagettftext' ) && function_exists( 'imagepng' ) && is_readable( self::font_path() );
	}

	/**
	 * Path to the bundled font (DejaVu Sans Bold, covers Estonian and other Latin-extended letters).
	 *
	 * @return string
	 */
	public static function font_path() {
		return (string) apply_filters( 'qsm_share_image_font', QSM_PLUGIN_PATH . 'assets/fonts/DejaVuSans-Bold.ttf' );
	}

	/**
	 * Returns the URL of the image for a result, creating it when needed.
	 *
	 * @param string $unique_id Public unique id of the result.
	 * @param string $message   Share message (may contain HTML).
	 * @param string $quiz_name Quiz name, shown small above the message.
	 * @param string $color     Background colour as hex (#rrggbb). Empty = default.
	 * @param string $background URL of a header image. When given, the message is written on the
	 *                          lower half of this image instead of on a plain coloured background.
	 * @return string URL of the PNG or an empty string when it cannot be made.
	 */
	public static function get_url( $unique_id, $message, $quiz_name = '', $color = '', $background = '' ) {
		if ( ! self::is_supported() ) {
			return '';
		}
		$message = self::plain_text( $message );
		if ( '' === $message ) {
			return '';
		}
		$color     = self::sanitize_color( $color );
		$site_name = self::plain_text( get_bloginfo( 'name' ) );
		$quiz_name = self::plain_text( $quiz_name );

		$upload = wp_upload_dir();
		if ( ! empty( $upload['error'] ) ) {
			return '';
		}
		$dir  = trailingslashit( $upload['basedir'] ) . 'qsm-share-images/';
		$bg_key = '';
		if ( '' !== $background ) {
			$bg_file = self::local_path( $background );
			$bg_key  = $background . ( $bg_file ? '|' . filemtime( $bg_file ) : '' );
		}
		$hash = substr( md5( wp_json_encode( array( $message, $quiz_name, $site_name, $color, $bg_key ) ) ), 0, 10 );
		$name = preg_replace( '/[^A-Za-z0-9]/', '', (string) $unique_id ) . '-' . $hash . '.png';
		$path = $dir . $name;
		$url  = trailingslashit( $upload['baseurl'] ) . 'qsm-share-images/' . $name;

		if ( file_exists( $path ) ) {
			return $url;
		}
		if ( ! wp_mkdir_p( $dir ) ) {
			return '';
		}
		if ( ! file_exists( $dir . 'index.php' ) ) {
			// phpcs:ignore WordPress.WP_SystemFileFunctions.file_system_operations_file_put_contents
			file_put_contents( $dir . 'index.php', "<?php\n// Silence is golden.\n" );
		}
		return self::render( $path, $message, $quiz_name, $site_name, $color, $background ) ? $url : '';
	}

	/**
	 * Converts the share message to plain text, keeping line breaks.
	 *
	 * @param string $text Text with optional HTML.
	 * @return string
	 */
	public static function plain_text( $text ) {
		$text = preg_replace( '#<br\s*/?>|</p>|</div>#i', "\n", (string) $text );
		$text = wp_strip_all_tags( $text );
		$text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
		$text = preg_replace( "/[ \t]+/u", ' ', $text );
		$text = preg_replace( "/\s*\n\s*/u", "\n", $text );
		return trim( $text );
	}

	/**
	 * Valid #rrggbb colour or the default blue.
	 *
	 * @param string $color Colour.
	 * @return string
	 */
	public static function sanitize_color( $color ) {
		$color = trim( (string) $color );
		if ( preg_match( '/^#?([0-9a-fA-F]{6})$/', $color, $m ) ) {
			return '#' . strtolower( $m[1] );
		}
		return '#007cba';
	}

	/**
	 * Draws the PNG.
	 *
	 * @return bool
	 */
	private static function render( $path, $message, $quiz_name, $site_name, $color, $background = '' ) {
		$font = self::font_path();
		$w    = self::WIDTH;
		$h    = self::HEIGHT;
		$img  = imagecreatetruecolor( $w, $h );
		if ( ! $img ) {
			return false;
		}
		if ( '' !== $background ) {
			$done = self::render_on_background( $img, $path, $message, $font, $background );
			if ( $done ) {
				return true;
			}
			// Background could not be loaded: fall back to the plain coloured image below.
		}
		$rgb  = sscanf( $color, '#%02x%02x%02x' );
		$bg   = imagecolorallocate( $img, $rgb[0], $rgb[1], $rgb[2] );
		// Light text on dark backgrounds, dark text on light ones.
		$lum  = ( 0.299 * $rgb[0] + 0.587 * $rgb[1] + 0.114 * $rgb[2] ) / 255;
		$fg   = $lum > 0.6 ? imagecolorallocate( $img, 20, 24, 28 ) : imagecolorallocate( $img, 255, 255, 255 );
		$soft = $lum > 0.6 ? imagecolorallocate( $img, 70, 76, 84 ) : imagecolorallocate( $img, 214, 232, 242 );
		imagefilledrectangle( $img, 0, 0, $w, $h, $bg );
		// Accent bar on the left edge.
		imagefilledrectangle( $img, 0, 0, 18, $h, $fg );

		$pad_x    = 90;
		$max_w    = $w - 2 * $pad_x;
		$top      = 70;
		$bottom   = $h - 70;
		$small    = 30;

		// Quiz name on top.
		$y = $top;
		if ( '' !== $quiz_name ) {
			$quiz_line = self::fit_single_line( $quiz_name, $font, $small, $max_w );
			imagettftext( $img, $small, 0, $pad_x, $y + $small, $soft, $font, $quiz_line );
			$y += $small + 40;
		}

		// Site name at the bottom.
		$footer_h = 0;
		if ( '' !== $site_name ) {
			$site_line = self::fit_single_line( $site_name, $font, $small, $max_w );
			imagettftext( $img, $small, 0, $pad_x, $bottom, $soft, $font, $site_line );
			$footer_h = $small + 40;
		}

		// Message: largest font size whose wrapped text fits the free area.
		$area_h = ( $bottom - $footer_h ) - $y;
		$size   = 84;
		$lines  = array();
		$line_h = 0;
		for ( ; $size >= 30; $size -= 4 ) {
			$lines  = self::wrap( $message, $font, $size, $max_w );
			$line_h = (int) round( $size * 1.3 );
			if ( count( $lines ) * $line_h <= $area_h ) {
				break;
			}
		}
		// Still too long at the smallest size: cut and add an ellipsis.
		$max_lines = max( 1, (int) floor( $area_h / $line_h ) );
		if ( count( $lines ) > $max_lines ) {
			$lines                  = array_slice( $lines, 0, $max_lines );
			$lines[ $max_lines - 1 ] = rtrim( $lines[ $max_lines - 1 ], " .,;:" ) . '…';
		}
		$block_h = count( $lines ) * $line_h;
		$ty      = $y + (int) max( 0, ( $area_h - $block_h ) / 2 ) + $size;
		foreach ( $lines as $line ) {
			imagettftext( $img, $size, 0, $pad_x, $ty, $fg, $font, $line );
			$ty += $line_h;
		}

		$ok = imagepng( $img, $path, 6 );
		imagedestroy( $img );
		return (bool) $ok;
	}

	/**
	 * Local file path for an image URL that lives in the uploads folder (empty if not local).
	 *
	 * @param string $url Image URL.
	 * @return string
	 */
	private static function local_path( $url ) {
		$upload = wp_upload_dir();
		$base   = set_url_scheme( $upload['baseurl'], 'http' );
		$check  = set_url_scheme( strtok( $url, '?' ), 'http' );
		if ( 0 === strpos( $check, $base . '/' ) ) {
			$file = $upload['basedir'] . '/' . rawurldecode( substr( $check, strlen( $base ) + 1 ) );
			if ( is_readable( $file ) ) {
				return $file;
			}
		}
		return '';
	}

	/**
	 * Loads the header image as a GD image, scaled and cropped to cover 1200x630.
	 *
	 * @param string $url Image URL.
	 * @return resource|\GdImage|null
	 */
	private static function load_background( $url ) {
		$data = '';
		$file = self::local_path( $url );
		if ( $file ) {
			// phpcs:ignore WordPress.WP_SystemFileFunctions.file_system_operations_file_get_contents
			$data = file_get_contents( $file );
		} elseif ( preg_match( '#^https?://#i', $url ) ) {
			$response = wp_remote_get( $url, array( 'timeout' => 10 ) );
			if ( ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ) {
				$data = wp_remote_retrieve_body( $response );
			}
		}
		if ( ! $data ) {
			return null;
		}
		$src = @imagecreatefromstring( $data ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! $src ) {
			return null;
		}
		$sw    = imagesx( $src );
		$sh    = imagesy( $src );
		$scale = max( self::WIDTH / $sw, self::HEIGHT / $sh );
		$cw    = (int) round( self::WIDTH / $scale );
		$ch    = (int) round( self::HEIGHT / $scale );
		$sx    = (int) floor( ( $sw - $cw ) / 2 );
		$sy    = (int) floor( ( $sh - $ch ) / 2 );
		$dst   = imagecreatetruecolor( self::WIDTH, self::HEIGHT );
		imagecopyresampled( $dst, $src, 0, 0, $sx, $sy, self::WIDTH, self::HEIGHT, $cw, $ch );
		imagedestroy( $src );
		return $dst;
	}

	/**
	 * Draws the message on the lower half of the header image.
	 *
	 * @param resource|\GdImage $img     Blank canvas (replaced by the background).
	 * @param string            $path    Where to save.
	 * @param string            $message Message.
	 * @param string            $font    Font path.
	 * @param string            $background Header image URL.
	 * @return bool
	 */
	private static function render_on_background( &$img, $path, $message, $font, $background ) {
		$bg = self::load_background( $background );
		if ( ! $bg ) {
			return false;
		}
		imagedestroy( $img );
		$img = $bg;
		$w   = self::WIDTH;
		$h   = self::HEIGHT;
		imagealphablending( $img, true );

		$top    = (int) round( $h * 0.55 );   // The lower half holds the message.
		$bottom = $h - 40;
		$pad_x  = 80;
		$max_w  = $w - 2 * $pad_x;

		// Soft dark veil over the lower part for contrast, whatever the header looks like.
		// It fades in over 70px so there is no visible edge across the header's own text.
		$fade_from = $top - 10;
		$fade_len  = 70;
		for ( $y = $fade_from; $y < $h; $y++ ) {
			$progress = min( 1, ( $y - $fade_from ) / $fade_len );
			$alpha    = (int) round( 127 - ( 127 - 92 ) * $progress );
			imageline( $img, 0, $y, $w, $y, imagecolorallocatealpha( $img, 0, 0, 0, $alpha ) );
		}

		$area_h = $bottom - $top;
		$size   = 56;
		$lines  = array();
		$line_h = 0;
		for ( ; $size >= 26; $size -= 2 ) {
			$lines  = self::wrap( $message, $font, $size, $max_w );
			$line_h = (int) round( $size * 1.3 );
			if ( count( $lines ) * $line_h <= $area_h ) {
				break;
			}
		}
		$max_lines = max( 1, (int) floor( $area_h / $line_h ) );
		if ( count( $lines ) > $max_lines ) {
			$lines                   = array_slice( $lines, 0, $max_lines );
			$lines[ $max_lines - 1 ] = rtrim( $lines[ $max_lines - 1 ], " .,;:" ) . '…';
		}
		$block_h = count( $lines ) * $line_h;
		$ty      = $top + (int) max( 0, ( $area_h - $block_h ) / 2 ) + $size;
		$white   = imagecolorallocate( $img, 255, 255, 255 );
		$shadow  = imagecolorallocatealpha( $img, 0, 0, 0, 70 );
		foreach ( $lines as $line ) {
			$lw = self::text_width( $line, $font, $size );
			$tx = (int) round( ( $w - $lw ) / 2 );
			imagettftext( $img, $size, 0, $tx + 2, $ty + 2, $shadow, $font, $line );
			imagettftext( $img, $size, 0, $tx, $ty, $white, $font, $line );
			$ty += $line_h;
		}
		$ok = imagepng( $img, $path, 6 );
		imagedestroy( $img );
		return (bool) $ok;
	}

	/**
	 * Width in pixels of a text.
	 */
	private static function text_width( $text, $font, $size ) {
		$box = imagettfbbox( $size, 0, $font, $text );
		return $box ? abs( $box[2] - $box[0] ) : 0;
	}

	/**
	 * Shortens a one-line text with an ellipsis so it fits.
	 */
	private static function fit_single_line( $text, $font, $size, $max_w ) {
		$text = str_replace( "\n", ' ', $text );
		if ( self::text_width( $text, $font, $size ) <= $max_w ) {
			return $text;
		}
		while ( mb_strlen( $text ) > 1 && self::text_width( $text . '…', $font, $size ) > $max_w ) {
			$text = mb_substr( $text, 0, -1 );
		}
		return rtrim( $text ) . '…';
	}

	/**
	 * Word-wraps a text (explicit line breaks are kept, over-long words are split).
	 *
	 * @return string[]
	 */
	private static function wrap( $text, $font, $size, $max_w ) {
		$out = array();
		foreach ( explode( "\n", $text ) as $paragraph ) {
			$line = '';
			foreach ( preg_split( '/\s+/u', $paragraph, -1, PREG_SPLIT_NO_EMPTY ) as $word ) {
				$try = '' === $line ? $word : $line . ' ' . $word;
				if ( self::text_width( $try, $font, $size ) <= $max_w ) {
					$line = $try;
					continue;
				}
				if ( '' !== $line ) {
					$out[] = $line;
				}
				// Split a single word that is wider than the line.
				while ( self::text_width( $word, $font, $size ) > $max_w && mb_strlen( $word ) > 1 ) {
					$cut = mb_strlen( $word ) - 1;
					while ( $cut > 1 && self::text_width( mb_substr( $word, 0, $cut ), $font, $size ) > $max_w ) {
						--$cut;
					}
					$out[] = mb_substr( $word, 0, $cut );
					$word  = mb_substr( $word, $cut );
				}
				$line = $word;
			}
			$out[] = $line;
		}
		return $out;
	}
}
