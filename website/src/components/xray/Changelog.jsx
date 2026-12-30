import Markdown from 'react-markdown';
import Breadcrumbs from '../Breadcrumbs';
import { getReleases } from '../../github/releases';
import { useMDXComponents } from '../../../mdx-components';

// The release notes are rendered with the same components as the docs pages.
// Their headings are shifted down: h1 is the page title and h2 the version.
const { h2: VersionHeading, h3, h4, h5, h6, ...components } = useMDXComponents();
const releaseNotesComponents = Object.fromEntries(
    Object.entries({ ...components, h1: h3, h2: h3, h3: h4, h4: h5, h5: h6, h6 })
        // Drop the `node` prop added by react-markdown, else it ends up as an HTML attribute
        .map(([name, Component]) => [name, ({ node, ...props }) => <Component {...props} />])
);

function ReleaseNotes({ body }) {
    // Remove the "Full Changelog" links since the repository is private
    const markdown = (body || '')
        .replace(/(\*\*)?Full Changelog(\*\*)?: https:\/\/github\.com\/brefphp\/xray-integration\/\S+/g, '')
        .trim();

    return (
        <Markdown components={releaseNotesComponents}>
            {markdown || 'No release notes provided.'}
        </Markdown>
    );
}

export default async function Changelog() {
    const rawReleases = await getReleases('brefphp/xray-integration', 20);

    // Format dates consistently on the server
    const releases = rawReleases ? rawReleases.map(release => {
        const date = new Date(release.publishedAt);
        const months = ['January', 'February', 'March', 'April', 'May', 'June',
                       'July', 'August', 'September', 'October', 'November', 'December'];
        return {
            ...release,
            formattedDate: `${months[date.getUTCMonth()]} ${date.getUTCDate()}, ${date.getUTCFullYear()}`
        };
    }) : [];

    if (!releases || releases.length === 0) {
        return (
            <div>
                <Breadcrumbs pages={[
                    { name: 'X-Ray', href: '/xray' },
                    { name: 'Documentation', href: '/xray/docs' },
                    { name: 'Changelog', href: '/xray/changelog' },
                ]} />
                <h1 className="text-4xl font-bold tracking-tight text-gray-900 mt-8">X-Ray Integration Changelog</h1>
                <div className="mt-6 text-lg leading-8 text-gray-600">
                    Latest updates and releases for the Bref X-Ray integration package.
                </div>
                <div className="mt-12 text-center">
                    <p className="text-gray-500">No releases found or unable to fetch releases.</p>
                </div>
            </div>
        );
    }

    return (
        <div>
            <Breadcrumbs pages={[
                { name: 'X-Ray', href: '/xray' },
                { name: 'Documentation', href: '/xray/docs' },
                { name: 'Changelog', href: '/xray/changelog' },
            ]} />
            <h1 className="text-4xl font-bold tracking-tight text-gray-900 mt-8">X-Ray Integration Changelog</h1>
            <div className="mt-6 text-lg leading-8 text-gray-600">
                Latest updates and releases for the Bref X-Ray integration package.
            </div>
            <div className="mt-8">
            {releases.map(release => (
                <div key={release.id} className="mb-12">
                    <VersionHeading>
                        {release.name || release.tagName}
                    </VersionHeading>
                    <p className="text-sm text-gray-500 mt-2 mb-4">
                        {release.formattedDate}
                    </p>
                    <ReleaseNotes body={release.body} />
                </div>
            ))}
            </div>
        </div>
    );
}
