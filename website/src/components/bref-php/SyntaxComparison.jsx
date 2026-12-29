'use client'

import { Children, useRef, useState } from 'react'
import { flushSync } from 'react-dom'

/**
 * Shows the same application configured with `bref.php` and `serverless.yml`.
 *
 * The children are 2 code blocks: `bref.php`, then `serverless.yml`. They stay regular code blocks
 * in the MDX files, so that they are highlighted, and readable in the Markdown version of the page.
 */
export function SyntaxComparison({ brefLines, serverlessLines, serverlessNote, children }) {
    const [expanded, setExpanded] = useState(false)
    const ref = useRef(null)
    const codeRef = useRef(null)
    const [brefCode, serverlessCode] = Children.toArray(children).filter((child) => typeof child !== 'string')

    const toggle = () => {
        const code = codeRef.current
        const animate = !window.matchMedia('(prefers-reduced-motion: reduce)').matches

        // The heights depend on the content: measure them before and after, and animate between the two
        const from = code.offsetHeight
        code.getAnimations().forEach((animation) => animation.cancel())
        flushSync(() => setExpanded(!expanded))
        if (animate) {
            code.animate({ height: [`${from}px`, `${code.offsetHeight}px`] }, { duration: 300, easing: 'ease-in-out' })
        }

        // The button is at the end of the code: without this, the reader would end up further down the page
        if (expanded && ref.current.getBoundingClientRect().top < 0) {
            ref.current.scrollIntoView({ behavior: animate ? 'smooth' : 'auto' })
        }
    }

    return (
        <div ref={ref} className="@container not-prose my-8 scroll-mt-24">
            <div className="grid gap-x-5 gap-y-8 @2xl:grid-cols-2">
                <div className="min-w-0">
                    <Header name="bref.php" lines={brefLines} highlighted />
                    <div className={`${CODE_CLASS} [&_pre]:!bg-blue-50/60 [&_pre]:!ring-1 [&_pre]:!ring-blue-300`}>
                        {brefCode}
                    </div>
                </div>
                <div className="flex min-w-0 flex-col">
                    <Header name="serverless.yml" lines={serverlessLines} note={serverlessNote} />
                    {/* Side by side, the collapsed code is as tall as `bref.php` */}
                    <div
                        ref={codeRef}
                        className={`relative overflow-hidden rounded-md ${expanded ? 'pb-14' : 'h-72 grow @2xl:h-auto'}`}
                    >
                        <div className={`${CODE_CLASS} ${expanded ? '' : '@2xl:absolute @2xl:inset-x-0 @2xl:top-0'}`}>
                            {serverlessCode}
                        </div>
                        <div
                            className={`pointer-events-none absolute inset-x-0 bottom-0 h-32 bg-linear-to-t from-white via-white/90 to-transparent transition-opacity duration-300 motion-reduce:transition-none ${expanded ? 'opacity-0' : ''}`}
                        />
                        <div className="absolute inset-x-0 bottom-3 flex justify-center">
                            <button
                                type="button"
                                aria-expanded={expanded}
                                onClick={toggle}
                                className="cursor-pointer rounded-full bg-white px-4 py-1.5 text-sm font-semibold text-gray-700 shadow-sm ring-1 ring-gray-300 hover:bg-gray-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-500"
                            >
                                {expanded ? 'Show less' : `Show all ${serverlessLines} lines`}
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    )
}

// The margins of the code blocks are for a page, not for a column
const CODE_CLASS = '[&>*]:!mt-0 [&_code]:!text-xs'

function Header({ name, lines, note, highlighted = false }) {
    return (
        <div className="mb-3 flex items-baseline justify-between gap-2">
            <span className="font-mono text-sm font-semibold text-gray-900">{name}</span>
            <span className="text-sm text-gray-500">
                <strong className={highlighted ? 'text-blue-700' : 'text-gray-900'}>{lines} lines</strong>
                {note && ` ${note}`}
            </span>
        </div>
    )
}
