import { useImporters } from '../shared/useImporters.js';
import { PageHeader } from './components/PageHeader.jsx';
import { ImporterList } from './components/ImporterList.jsx';

export function MainPage() {
	const { importers, isLoading, error, deleteImporter, refetch } =
		useImporters();

	return (
		<div className="p-6">
			<PageHeader />
			<ImporterList
				importers={ importers }
				isLoading={ isLoading }
				error={ error }
				onDelete={ deleteImporter }
				onRetry={ refetch }
			/>
		</div>
	);
}
