/**
 * pppeDrawQR — render a QR code onto a <canvas> element.
 *
 * Depends on: qrcode.js (qrcode-generator by Kazuhiko Arase, MIT licence)
 *
 * @param {HTMLCanvasElement} canvas  The target canvas element.
 * @param {string}            text    The URL (or any string) to encode.
 * @param {number}            size    Canvas width/height in pixels (e.g. 256).
 */
function pppeDrawQR( canvas, text, size ) {
	var qr = qrcode( 0, 'M' ); // typeNumber 0 = auto-detect version
	qr.addData( text );
	qr.make();

	var count  = qr.getModuleCount();
	var ctx    = canvas.getContext( '2d' );
	var module = size / count;

	ctx.clearRect( 0, 0, size, size );

	// White background.
	ctx.fillStyle = '#ffffff';
	ctx.fillRect( 0, 0, size, size );

	// Dark modules.
	ctx.fillStyle = '#000000';
	for ( var row = 0; row < count; row++ ) {
		for ( var col = 0; col < count; col++ ) {
			if ( qr.isDark( row, col ) ) {
				ctx.fillRect(
					Math.floor( col * module ),
					Math.floor( row * module ),
					Math.ceil( module ),
					Math.ceil( module )
				);
			}
		}
	}
}
