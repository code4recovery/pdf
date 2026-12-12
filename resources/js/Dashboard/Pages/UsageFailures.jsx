import { Link } from '@inertiajs/react';
import DataTable from '../Components/DataTable';
import { failureMeaning, outcomeLabel } from '../outcomes';

const columns = [
    {
        id: 'host',
        header: 'Site',
        accessorFn: (row) => row.host || 'Not a web address',
        sortFn: 'text',
    },
    {
        id: 'reason',
        header: 'Latest Reason',
        accessorFn: (row) => `${outcomeLabel(row.outcome)} ${failureMeaning(row)}`,
        sortFn: 'text',
        cell: ({ row }) => (
            <>
                {outcomeLabel(row.original.outcome)}
                <div className="text-muted small">{failureMeaning(row.original)}</div>
            </>
        ),
    },
    {
        id: 'status',
        header: 'Feed Status',
        accessorFn: (row) => row.upstream_status ?? undefined,
        sortUndefined: 'last',
        cell: ({ getValue }) => getValue() ?? '—',
        meta: { numeric: true },
    },
    { id: 'form', header: 'At the Form', accessorKey: 'form_failures', sortDescFirst: true, meta: { numeric: true } },
    { id: 'pdf', header: 'At the PDF', accessorKey: 'pdf_failures', sortDescFirst: true, meta: { numeric: true } },
    {
        id: 'last_failure',
        header: 'Last Failure',
        accessorKey: 'last_failure',
        sortDescFirst: true,
        cell: ({ getValue }) => <span className="text-nowrap">{getValue()}</span>,
    },
    {
        id: 'last_success',
        header: 'Last Success',
        accessorFn: (row) => row.last_success ?? undefined,
        sortDescFirst: true,
        sortUndefined: 'last',
        cell: ({ getValue }) => <span className="text-nowrap">{getValue() ?? 'Never'}</span>,
    },
];

export default function UsageFailures({ sites }) {
    return (
        <main className="container-lg my-5">
            <div className="d-flex justify-content-between align-items-center mb-4">
                <h1 className="h3 mb-0">Failures by Site</h1>
                <Link href="/usage" className="btn btn-secondary btn-sm">
                    Back to dashboard
                </Link>
            </div>

            <p className="text-muted">
                {sites.length} {sites.length === 1 ? 'site has' : 'sites have'} had a feed fail. Counts are all
                time. Click a column heading to sort.
            </p>

            <DataTable columns={columns} data={sites} searchPlaceholder="Search sites" />
        </main>
    );
}
