/** A value shown as indented JSON, in the "Debug user" dialog */
export function DebugJson({value, testId}: {value: unknown; testId?: string}) {
    return (
        <pre
            data-testid={testId}
            className="max-h-[40vh] overflow-auto rounded-md bg-muted p-3 text-xs"
        >
            {JSON.stringify(value, null, 2)}
        </pre>
    );
}
