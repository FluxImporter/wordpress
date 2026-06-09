export function WizardLayout( { indicator, content } ) {
	return (
		<div className="grid grid-cols-1 gap-6 lg:grid-cols-[minmax(0,16rem)_1fr]">
			<aside className="rounded-lg border border-gray-200 bg-gray-50 p-4">
				{ indicator }
			</aside>
			<section className="rounded-lg border border-gray-200 bg-white p-6">
				{ content }
			</section>
		</div>
	);
}
