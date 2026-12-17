( function () {
	const { registerPaymentMethod } = window.wc.wcBlocksRegistry;
	const { getSetting } = window.wc.wcSettings;
	const { createElement } = window.wp.element;
	const { decodeEntities } = window.wp.htmlEntities;

	const settings = getSetting( 'lenden_data', {} );
	const title = decodeEntities( settings.title || 'bKash, Nagad, Rocket & more' );
	const description = decodeEntities( settings.description || '' );

	const Label = () =>
		createElement(
			'span',
			{ style: { display: 'inline-flex', alignItems: 'center', gap: '8px' } },
			settings.icon ? createElement( 'img', { src: settings.icon, alt: '', style: { maxHeight: '24px' } } ) : null,
			title
		);

	const Content = () => ( description ? createElement( 'p', null, description ) : null );

	registerPaymentMethod( {
		name: 'lenden',
		label: createElement( Label ),
		content: createElement( Content ),
		edit: createElement( Content ),
		canMakePayment: () => true,
		ariaLabel: title,
		supports: { features: settings.supports || [ 'products' ] },
	} );
} )();
