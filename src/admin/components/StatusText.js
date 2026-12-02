import { Icon, check, closeSmall, lineSolid } from '@wordpress/icons';

const ICONS = {
	success: check,
	error: closeSmall,
	neutral: lineSolid,
};

/**
 * A status in a table: plain text, its tone given by a small icon only
 * (green tick, red cross, grey dash), as sober as WordPress's own lists.
 *
 * @param {Object} props
 * @param {'success'|'error'|'neutral'} props.tone
 * @param {*}                           props.children The status label.
 */
export default function StatusText( { tone = 'neutral', children } ) {
	return (
		<span className={ `mdf-status mdf-status--${ tone }` }>
			<Icon icon={ ICONS[ tone ] || lineSolid } size={ 18 } />
			{ children }
		</span>
	);
}
