( function ( blocks, element, blockEditor, i18n ) {
	const el = element.createElement;
	const __ = i18n.__;
	const useBlockProps = blockEditor.useBlockProps;

	blocks.registerBlockType( 'power-chatbot/embedded-chatbot', {
		edit: function () {
			// Read inside edit() so re-renders pick up changes without a full page reload.
			const editorData = globalThis.wpeAiChatbotBlockEditor || {};
			const isEmbeddedLayout = editorData.currentLayout === 'embedded_block';

			const activeStyle = {
				border: '2px solid #7c3aed',
				borderRadius: '4px',
				padding: '24px',
				textAlign: 'center',
				background: '#faf5ff',
				color: '#555',
				minHeight: '200px',
				display: 'flex',
				flexDirection: 'column',
				alignItems: 'center',
				justifyContent: 'center',
			};

			const inactiveStyle = {
				border: '2px dashed #c0c0c0',
				borderRadius: '4px',
				padding: '24px',
				textAlign: 'center',
				background: '#f9f9f9',
				color: '#555',
			};

			const blockProps = useBlockProps( {
				style: isEmbeddedLayout ? activeStyle : inactiveStyle,
			} );

			return el(
				'div',
				blockProps,
				el(
					'div',
					{ style: { fontSize: '32px', marginBottom: '8px' } },
					'💬'
				),
				el(
					'strong',
					{},
					__( 'AI Chatbot — Embedded Block', 'wpe-ai-chatbot' )
				),
				el(
					'p',
					{ style: { margin: '8px 0 0', fontSize: '13px' } },
					isEmbeddedLayout
						? __( 'The chatbot will render here on the frontend.', 'wpe-ai-chatbot' )
						: __( 'The chatbot will appear here when "Embedded Block" is the active layout.', 'wpe-ai-chatbot' )
				),
				editorData.settingsUrl
					? el(
							'a',
							{
								href: editorData.settingsUrl,
								target: '_blank',
								rel: 'noopener noreferrer',
								style: { margin: '12px 0 0', fontSize: '13px', color: '#7c3aed' },
							},
							__( 'Chatbot Settings →', 'wpe-ai-chatbot' )
					  )
					: null
			);
		},

		save: function () {
			return null;
		},
	} );
} )( globalThis.wp.blocks, globalThis.wp.element, globalThis.wp.blockEditor, globalThis.wp.i18n );
