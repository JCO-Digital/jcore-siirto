import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * The text of an API error. WordPress answers a request that hit a PHP fatal
 * error with an HTML message, which would otherwise show its tags.
 *
 * @param {Object} e Error from apiFetch.
 * @return {string} Plain text.
 */
export function errorText( e ) {
	const message = String( e?.message ?? e ?? '' );
	if ( ! message.includes( '<' ) ) {
		return message;
	}
	return (
		new window.DOMParser().parseFromString( message, 'text/html' ).body
			.textContent || message
	);
}

/**
 * Formats a byte count for people.
 *
 * @param {number} bytes Byte count.
 * @return {string} Formatted size.
 */
export function formatBytes( bytes ) {
	const units = [ 'B', 'KB', 'MB', 'GB', 'TB' ];
	let value = Number( bytes ) || 0;
	let unit = 0;
	while ( value >= 1024 && unit < units.length - 1 ) {
		value /= 1024;
		unit++;
	}
	return `${ value.toFixed( unit === 0 ? 0 : 1 ) } ${ units[ unit ] }`;
}

/**
 * Formats a UTC MySQL datetime in the browser's locale.
 *
 * @param {string|null} value `YYYY-MM-DD HH:MM:SS` in UTC.
 * @return {string} Local date and time, or a dash.
 */
export function formatDate( value ) {
	if ( ! value ) {
		return '—';
	}
	return new Date( value.replace( ' ', 'T' ) + 'Z' ).toLocaleString();
}

/**
 * Formats a duration roughly, the way a time estimate should read.
 *
 * @param {number} seconds Seconds.
 * @return {string} Duration.
 */
export function formatDuration( seconds ) {
	const minutes = Math.round( ( Number( seconds ) || 0 ) / 60 );
	if ( minutes < 1 ) {
		return __( 'less than a minute', 'jcore-siirto' );
	}
	if ( minutes < 60 ) {
		return sprintf(
			/* translators: %d: number of minutes */
			_n( '%d minute', '%d minutes', minutes, 'jcore-siirto' ),
			minutes
		);
	}
	return sprintf(
		/* translators: 1: hours, 2: minutes */
		__( '%1$d h %2$d min', 'jcore-siirto' ),
		Math.floor( minutes / 60 ),
		minutes % 60
	);
}

/**
 * Labels for the file groups.
 *
 * @return {Object<string, string>} Root name to label.
 */
export function rootLabels() {
	return {
		themes: __( 'Themes', 'jcore-siirto' ),
		plugins: __( 'Plugins', 'jcore-siirto' ),
		'mu-plugins': __( 'Must-use plugins', 'jcore-siirto' ),
		uploads: __( 'Media library (uploads)', 'jcore-siirto' ),
		content: __(
			'Other wp-content files (languages, fonts…)',
			'jcore-siirto'
		),
		root: __(
			'Static files in the site root (robots.txt, verification files)',
			'jcore-siirto'
		),
		vendor: __(
			'Composer packages in the site root (vendor, e.g. Timber)',
			'jcore-siirto'
		),
	};
}

/**
 * Describes a number of rows.
 *
 * @param {number} count Row count.
 * @return {string} Text.
 */
export function rowsText( count ) {
	return sprintf(
		/* translators: %s: number of rows */
		_n( '%s row', '%s rows', count, 'jcore-siirto' ),
		Number( count ).toLocaleString()
	);
}
