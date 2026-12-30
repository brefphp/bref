const STYLES = {
    step: 'border-gray-200 bg-white text-gray-700',
    live: 'border-blue-400 bg-blue-50 font-semibold text-blue-900',
    risk: 'border-amber-400 bg-amber-50 text-amber-900',
}

/**
 * The order of a deployment with `serverless.yml` and `bref.php`: when the new code receives traffic, and when
 * the database is migrated.
 */
export function DeploymentSteps() {
    return (
        <figure className="@container not-prose my-8">
            <div className="grid gap-x-5 gap-y-8 @2xl:grid-cols-2">
                <Deployment name="serverless.yml" duration="40 s">
                    <Step className="grow-[2]" detail="Infrastructure and code">CloudFormation deployment</Step>
                    <Step type="live">New code receives traffic</Step>
                    <Step type="risk" className="grow-[2]" detail="15 s or more"><strong>New code, old DB schema</strong></Step>
                    <Step detail="Separate command">Run migrations</Step>
                </Deployment>
                <Deployment name="bref.php" duration="15 s" highlighted>
                    <Step detail="If it changed">Update infrastructure</Step>
                    <Step>Upload new assets</Step>
                    <Step detail="No traffic">Upload new code</Step>
                    <Step>Run migrations, health checks, hooks…</Step>
                    <Step type="risk" detail="1 to 2 s">Warm up</Step>
                    <Step type="live">New code receives traffic</Step>
                </Deployment>
            </div>
            <figcaption className="mt-4 text-center text-sm text-gray-500">
                Steps in order, not to scale. In yellow, the time when the code and the database schema do not match.
            </figcaption>
        </figure>
    )
}

function Deployment({ name, duration, highlighted = false, children }) {
    return (
        <div className={`flex flex-col rounded-xl p-4 ring-1 ${highlighted ? 'bg-blue-50/40 ring-blue-300' : 'bg-gray-50 ring-gray-200'}`}>
            <div className="mb-4 flex items-baseline justify-between gap-2">
                <span className="font-mono text-sm font-semibold text-gray-900">{name}</span>
                <span className="text-sm text-gray-500">
                    Code only: <strong className={highlighted ? 'text-blue-700' : 'text-gray-900'}>{duration}</strong>
                </span>
            </div>
            <ol className="flex grow flex-col gap-2">{children}</ol>
        </div>
    )
}

function Step({ type = 'step', detail, className = '', children }) {
    return (
        <li className={`flex min-h-11 items-center justify-between gap-3 rounded-lg border px-3 py-2 text-sm ${STYLES[type]} ${className}`}>
            <span>{children}</span>
            {detail && <span className="shrink-0 text-xs font-normal opacity-75">{detail}</span>}
        </li>
    )
}
