/**
 * Menu editor for Telegram AI → Menu.
 *
 * Works on a plain tree (window.tgaiMenu.items) and writes it as JSON into
 * #tgai-menu-json when the form is submitted. The server validates everything again.
 */
( function () {
	'use strict';

	const data = window.tgaiMenu || { items: [], files: {}, maxDepth: 3, i18n: {} };
	const t = data.i18n;
	const root = document.getElementById( 'tgai-menu-editor' );
	const form = document.getElementById( 'tgai-menu-form' );
	const output = document.getElementById( 'tgai-menu-json' );
	const files = Object.assign( {}, data.files );
	const TYPES = [ 'text', 'url', 'files', 'submenu' ];

	if ( ! root || ! form ) {
		return;
	}

	let items = normalize( Array.isArray( data.items ) ? data.items : [] );
	const open = new Set(); // ids of expanded items

	function uid() {
		return 'm' + Math.random().toString( 36 ).slice( 2, 10 );
	}

	function normalize( list ) {
		return list.map( ( item ) => ( {
			id: item.id || uid(),
			label: item.label || '',
			command: item.command || '',
			type: TYPES.includes( item.type ) ? item.type : 'text',
			text: item.text || '',
			url: item.url || '',
			files: Array.isArray( item.files ) ? item.files.map( ( f ) => ( { id: +f.id, caption: f.caption || '' } ) ) : [],
			children: normalize( Array.isArray( item.children ) ? item.children : [] ),
		} ) );
	}

	function blank() {
		return { id: uid(), label: '', command: '', type: 'text', text: '', url: '', files: [], children: [] };
	}

	// --------------------------------------------------------------- DOM helpers

	function el( tag, attrs, children ) {
		const node = document.createElement( tag );
		Object.entries( attrs || {} ).forEach( ( [ key, value ] ) => {
			if ( 'class' === key ) {
				node.className = value;
			} else if ( key.startsWith( 'on' ) ) {
				node.addEventListener( key.slice( 2 ), value );
			} else if ( 'text' === key ) {
				node.textContent = value;
			} else if ( value !== false && value !== null && value !== undefined ) {
				node.setAttribute( key, value === true ? '' : value );
			}
		} );
		( children || [] ).forEach( ( child ) => child && node.appendChild( 'string' === typeof child ? document.createTextNode( child ) : child ) );
		return node;
	}

	function field( label, input, hint ) {
		return el( 'label', { class: 'tgai-field' }, [
			el( 'span', { class: 'tgai-field__label', text: label } ),
			input,
			hint ? el( 'span', { class: 'description', text: hint } ) : null,
		] );
	}

	// --------------------------------------------------------------- rendering

	function render() {
		const scroll = window.scrollY;
		root.innerHTML = '';
		root.appendChild( list( items, 1 ) );
		root.appendChild(
			el( 'p', {}, [
				el( 'button', {
					type: 'button',
					class: 'button button-primary',
					text: t.addItem,
					onclick: () => {
						const item = blank();
						items.push( item );
						open.add( item.id );
						render();
						focusLabel( item.id );
					},
				} ),
			] )
		);
		window.scrollTo( 0, scroll );
	}

	function focusLabel( id ) {
		const input = root.querySelector( '[data-label-for="' + id + '"]' );
		if ( input ) {
			input.focus();
		}
	}

	function list( level, depth ) {
		if ( ! level.length ) {
			return el( 'p', { class: 'tgai-empty', text: t.empty } );
		}
		return el( 'ol', { class: 'tgai-items' }, level.map( ( item, index ) => row( level, item, index, depth ) ) );
	}

	function row( level, item, index, depth ) {
		const isOpen = open.has( item.id );
		const summary = el( 'div', { class: 'tgai-item__head' }, [
			el( 'button', {
				type: 'button',
				class: 'tgai-item__toggle',
				'aria-expanded': isOpen ? 'true' : 'false',
				onclick: () => {
					isOpen ? open.delete( item.id ) : open.add( item.id );
					render();
				},
			}, [
				el( 'span', { class: 'dashicons ' + ( isOpen ? 'dashicons-arrow-down-alt2' : 'dashicons-arrow-right-alt2' ) } ),
				el( 'strong', { text: item.label || t.untitled } ),
				el( 'span', { class: 'tgai-badge tgai-badge--' + item.type, text: t[ item.type ] + ( 'submenu' === item.type ? ' · ' + item.children.length : '' ) + ( 'files' === item.type ? ' · ' + item.files.length : '' ) } ),
				item.command ? el( 'code', { text: '/' + item.command } ) : null,
			] ),
			el( 'span', { class: 'tgai-item__tools' }, [
				el( 'button', { type: 'button', class: 'button-link', title: t.up, 'aria-label': t.up, disabled: 0 === index, onclick: () => move( level, index, -1 ) }, [ el( 'span', { class: 'dashicons dashicons-arrow-up-alt' } ) ] ),
				el( 'button', { type: 'button', class: 'button-link', title: t.down, 'aria-label': t.down, disabled: index === level.length - 1, onclick: () => move( level, index, 1 ) }, [ el( 'span', { class: 'dashicons dashicons-arrow-down-alt' } ) ] ),
				el( 'button', {
					type: 'button',
					class: 'button-link button-link-delete',
					text: t.remove,
					onclick: () => {
						if ( ( item.children.length || item.files.length || item.label ) && ! window.confirm( t.confirmRemove ) ) {
							return;
						}
						level.splice( index, 1 );
						render();
					},
				} ),
			] ),
		] );

		const li = el( 'li', { class: 'tgai-item' + ( isOpen ? ' is-open' : '' ) }, [ summary ] );
		if ( isOpen ) {
			li.appendChild( body( item, depth ) );
		}
		return li;
	}

	function body( item, depth ) {
		const box = el( 'div', { class: 'tgai-item__body' } );

		const label = el( 'input', { type: 'text', class: 'regular-text', value: item.label, maxlength: 64, 'data-label-for': item.id } );
		label.addEventListener( 'input', () => {
			item.label = label.value;
			const strong = box.parentNode && box.parentNode.querySelector( '.tgai-item__toggle strong' );
			if ( strong ) {
				strong.textContent = item.label || t.untitled;
			}
		} );

		const command = el( 'input', { type: 'text', class: 'regular-text code', value: item.command, placeholder: 'catalogs', maxlength: 33, pattern: '/?[a-z0-9_]{1,32}' } );
		command.addEventListener( 'input', () => {
			item.command = command.value.trim().replace( /^\//, '' ).toLowerCase();
		} );

		box.appendChild( el( 'div', { class: 'tgai-row' }, [ field( t.label, label ), field( t.command, command ) ] ) );

		// Action type.
		const types = el( 'fieldset', { class: 'tgai-types' }, [ el( 'legend', { text: t.type } ) ] );
		TYPES.forEach( ( type ) => {
			const disabled = 'submenu' === type && depth >= data.maxDepth;
			const radio = el( 'input', { type: 'radio', name: 'tgai-type-' + item.id, value: type, checked: item.type === type, disabled } );
			radio.addEventListener( 'change', () => {
				item.type = type;
				render();
			} );
			types.appendChild( el( 'label', { title: disabled ? t.maxDepth : '' }, [ radio, ' ' + t[ type ] ] ) );
		} );
		box.appendChild( types );

		if ( 'url' === item.type ) {
			const url = el( 'input', { type: 'url', class: 'large-text code', value: item.url, placeholder: 'https://' } );
			url.addEventListener( 'input', () => ( item.url = url.value.trim() ) );
			box.appendChild( field( t.link, url ) );
		}

		const text = el( 'textarea', { class: 'large-text', rows: 'text' === item.type ? 4 : 2 } );
		text.value = item.text;
		text.addEventListener( 'input', () => ( item.text = text.value ) );
		box.appendChild( field( t.message, text, t.messageHint[ item.type ] ) );

		if ( 'files' === item.type ) {
			box.appendChild( fileList( item ) );
		}

		if ( 'submenu' === item.type ) {
			const sub = el( 'div', { class: 'tgai-submenu' } );
			sub.appendChild( list( item.children, depth + 1 ) );
			sub.appendChild(
				el( 'button', {
					type: 'button',
					class: 'button',
					text: t.addChild,
					onclick: () => {
						const child = blank();
						item.children.push( child );
						open.add( child.id );
						render();
						focusLabel( child.id );
					},
				} )
			);
			box.appendChild( sub );
		}

		return box;
	}

	function fileList( item ) {
		const wrap = el( 'div', { class: 'tgai-files' } );

		item.files.forEach( ( file, index ) => {
			const info = files[ file.id ] || { title: '#' + file.id, filename: '', size: '', icon: '' };
			const caption = el( 'input', { type: 'text', class: 'regular-text', value: file.caption, placeholder: t.caption, maxlength: 1000 } );
			caption.addEventListener( 'input', () => ( file.caption = caption.value ) );

			wrap.appendChild(
				el( 'div', { class: 'tgai-file' }, [
					info.icon ? el( 'img', { src: info.icon, alt: '', width: 40, height: 40 } ) : el( 'span', { class: 'dashicons dashicons-media-document' } ),
					el( 'div', { class: 'tgai-file__name' }, [
						el( 'strong', { text: info.title } ),
						el( 'span', { class: 'description', text: [ info.filename, info.size ].filter( Boolean ).join( ' · ' ) } ),
					] ),
					caption,
					el( 'button', {
						type: 'button',
						class: 'button-link button-link-delete',
						text: t.removeFile,
						onclick: () => {
							item.files.splice( index, 1 );
							render();
						},
					} ),
				] )
			);
		} );

		wrap.appendChild(
			el( 'button', {
				type: 'button',
				class: 'button',
				text: t.addFiles,
				onclick: () => pickFiles( item ),
			} )
		);
		return wrap;
	}

	function pickFiles( item ) {
		if ( ! window.wp || ! window.wp.media ) {
			return;
		}
		const frame = window.wp.media( { title: t.chooseFiles, multiple: true, button: { text: t.addFiles } } );
		frame.on( 'select', () => {
			frame.state().get( 'selection' ).each( ( attachment ) => {
				const a = attachment.toJSON();
				files[ a.id ] = {
					title: a.title || a.filename,
					filename: a.filename || '',
					size: a.filesizeHumanReadable || '',
					icon: a.sizes && a.sizes.thumbnail ? a.sizes.thumbnail.url : a.icon || '',
				};
				if ( ! item.files.some( ( f ) => f.id === a.id ) ) {
					item.files.push( { id: a.id, caption: '' } );
				}
			} );
			render();
		} );
		frame.open();
	}

	function move( level, index, step ) {
		const target = index + step;
		if ( target < 0 || target >= level.length ) {
			return;
		}
		const [ item ] = level.splice( index, 1 );
		level.splice( target, 0, item );
		render();
	}

	form.addEventListener( 'submit', () => {
		output.value = JSON.stringify( items );
	} );

	render();
} )();
