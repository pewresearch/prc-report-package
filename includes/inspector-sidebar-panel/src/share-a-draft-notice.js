/**
 * WordPress Dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { _n, sprintf } from '@wordpress/i18n';
import { useDispatch, useSelect } from '@wordpress/data';
import { useCallback, useEffect, useRef } from '@wordpress/element';
import { store as editorStore } from '@wordpress/editor';
import { store as noticesStore } from '@wordpress/notices';

const NOTICE_ID = 'prc-report-package-share-a-draft-skipped';
const LINKS_CHANGED_EVENT = 'prc-share-a-draft-links-changed';
const LINKS_PATH_PATTERN = /\/shareadraft\/v1\/preview-links/;

/**
 * Tell the editor when a Share a Draft link is created or revoked. The plugin
 * exposes no JavaScript hook, so a middleware watches its REST calls.
 */
apiFetch.use((options, next) => {
	const result = next(options);
	const method = (options.method || 'GET').toUpperCase();
	const path = options.path || options.url || '';
	if ('GET' !== method && LINKS_PATH_PATTERN.test(path)) {
		const notify = () =>
			window.dispatchEvent(new window.CustomEvent(LINKS_CHANGED_EVENT));
		result.then(notify, () => {});
	}
	return result;
});

/**
 * Warn when a Share a Draft link on a report package does not open every chapter.
 * Chapters that the link creator cannot edit are skipped on purpose.
 *
 * @param {Object} props
 * @param {number} props.postId Package post ID.
 * @return {null} Renders no markup. The warning is a core editor notice.
 */
export default function ShareADraftNotice({ postId }) {
	const { createNotice, removeNotice } = useDispatch(noticesStore);
	const isSaving = useSelect(
		(select) => select(editorStore).isSavingPost(),
		[]
	);
	const wasSaving = useRef(false);

	const refresh = useCallback(async () => {
		try {
			const status = await apiFetch({
				path: `/prc-api/v3/report-package/${postId}/share-a-draft`,
			});
			const skipped = status?.skipped ?? [];
			if (0 === skipped.length) {
				removeNotice(NOTICE_ID);
				return;
			}
			const names = skipped
				.map(({ id, title }) => title || `#${id}`)
				.join(', ');
			createNotice(
				'warning',
				sprintf(
					/* translators: 1: number of chapters, 2: chapter titles. */
					_n(
						'The Share a Draft link does not open %1$d chapter because you cannot edit it: %2$s. Ask an editor of that chapter to share it.',
						'The Share a Draft link does not open %1$d chapters because you cannot edit them: %2$s. Ask an editor of those chapters to share them.',
						skipped.length,
						'prc-report-package'
					),
					skipped.length,
					names
				),
				{ id: NOTICE_ID, isDismissible: true }
			);
		} catch (error) {
			removeNotice(NOTICE_ID);
		}
	}, [postId, createNotice, removeNotice]);

	useEffect(() => {
		refresh();
		window.addEventListener(LINKS_CHANGED_EVENT, refresh);
		return () => {
			window.removeEventListener(LINKS_CHANGED_EVENT, refresh);
			removeNotice(NOTICE_ID);
		};
	}, [refresh, removeNotice]);

	useEffect(() => {
		if (wasSaving.current && !isSaving) {
			refresh();
		}
		wasSaving.current = isSaving;
	}, [isSaving, refresh]);

	return null;
}
