export function SelectableCard( { title, description, isSelected, onClick } ) {
	return (
		<button
			type="button"
			onClick={ onClick }
			data-selected={ isSelected ? 'true' : 'false' }
			className={ cardClasses( isSelected ) }
		>
			<span className="block text-base font-semibold text-gray-900">
				{ title }
			</span>
			<span className="mt-1 block text-sm text-gray-600">
				{ description }
			</span>
		</button>
	);
}

function cardClasses( isSelected ) {
	const base =
		'flex flex-col items-start rounded-lg border p-4 text-left transition';
	if ( isSelected ) {
		return `${ base } border-blue-500 bg-blue-50 ring-2 ring-blue-500`;
	}
	return `${ base } border-gray-200 bg-white hover:border-gray-300 hover:bg-gray-50`;
}
