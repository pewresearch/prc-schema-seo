/**
 * Field module: JS parts of the SEO list fields that `DataViews_Provider`
 * declares in PHP.
 */
import { __ } from '@wordpress/i18n';

export default {
	seoDescription: {
		render: ({ item }) => {
			const text = item.seoDescription || '';
			return text.length > 80 ? `${text.slice(0, 77)}...` : text;
		},
	},
	noindex: {
		getValue: ({ item }) => (item.noindex ? 'noindexed' : 'indexed'),
		render: ({ item }) =>
			item.noindex
				? __('Noindex', 'prc-schema-seo')
				: __('Indexed', 'prc-schema-seo'),
	},
	schemaType: {
		render: ({ item }) => item.schemaType || '',
	},
	primaryTerm: {
		getValue: ({ item }) =>
			item.primaryTermId ? String(item.primaryTermId) : '',
		render: ({ item }) => item.primaryTerm || '',
	},
};
