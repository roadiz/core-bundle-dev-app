import RoadizElement from '~/utils/custom-element/RoadizElement'

/**
 * Custom element that fetches and displays entity thumbnails.
 *
 * Usage:
 * <rz-entity-thumbnail entity-class="RZ\Roadiz\CoreBundle\Entity\User" entity-id="test@test.test"></rz-entity-thumbnail>
 * <rz-entity-thumbnail entity-class="RZ\Roadiz\CoreBundle\Entity\Document" entity-id="42" size="large"></rz-entity-thumbnail>
 */
export default class RzEntityThumbnail extends RoadizElement {
    private entityClass: string | null = null
    private entityId: string | null = null
    private loading = true
    private error: string | null = null
    private thumbnailData: {
        url: string | null
        alt: string | null
        title: string | null
        width: number | null
        height: number | null
    } | null = null
    // Added properties for lazy loading via IntersectionObserver
    private intersectionObserver: IntersectionObserver | null = null
    private hasRequested = false

    constructor() {
        super()
    }

    connectedCallback() {
        this.entityClass = this.getAttribute('entity-class')
        this.entityId = this.getAttribute('entity-id')

        // Documented `size` attribute (small, medium, large): maps to the size modifier class
        const size = this.getAttribute('size')
        if (size === 'small' || size === 'medium' || size === 'large') {
            this.classList.add(`rz-entity-thumbnail--${size}`)
        }

        // Defer fetching until element is visible; show placeholder (not loading spinner yet)
        this.loading = false
        this.render()

        // Initialize IntersectionObserver to trigger fetch when visible
        this.intersectionObserver = new IntersectionObserver(
            (entries) => {
                for (const entry of entries) {
                    if (entry.isIntersecting && !this.hasRequested) {
                        this.hasRequested = true
                        this.loading = true
                        this.render() // show spinner while fetching
                        this.fetchThumbnail()
                        // We only need to fetch once
                        if (this.intersectionObserver) {
                            this.intersectionObserver.disconnect()
                            this.intersectionObserver = null
                        }
                    }
                }
            },
            {
                root: null,
                threshold: 0.1, // trigger when at least 10% visible
            },
        )

        this.intersectionObserver.observe(this)
    }

    disconnectedCallback() {
        // Clean up observer if element is removed
        if (this.intersectionObserver) {
            this.intersectionObserver.disconnect()
            this.intersectionObserver = null
        }
    }

    private async fetchThumbnail() {
        if (!this.entityClass || !this.entityId) {
            this.error = 'Missing entity-class or entity-id attribute'
            this.loading = false
            this.render()
            return
        }

        try {
            const params = new URLSearchParams({
                class: this.entityClass,
                id: this.entityId,
            })

            const response = await fetch(
                `/rz-admin/ajax/entity-thumbnail?${params.toString()}`,
                {
                    method: 'GET',
                    headers: {
                        Accept: 'application/json',
                    },
                    credentials: 'same-origin',
                },
            )

            if (!response.ok) {
                throw new Error(`HTTP error! status: ${response.status}`)
            }

            this.thumbnailData = await response.json()
            this.loading = false
            this.render()
        } catch (err) {
            this.error = err instanceof Error ? err.message : 'Unknown error'
            this.loading = false
            this.render()
        }
    }
    private render() {
        this.classList.toggle('rz-entity-thumbnail--loading', this.loading)

        if (this.loading) {
            this.innerHTML = `<div class="rz-entity-thumbnail__spinner"></div>`
            return
        }

        if (this.error) {
            this.innerHTML = `<div class="rz-entity-thumbnail__placeholder">!</div>`
            this.setAttribute('title', this.error)
            return
        }

        if (!this.thumbnailData || !this.thumbnailData.url) {
            this.innerHTML = `<div class="rz-entity-thumbnail__placeholder"></div>`
            if (this.thumbnailData?.title) {
                this.setAttribute('title', this.thumbnailData.title)
            }
            return
        }

        const title = this.thumbnailData.title || ''

        const image = document.createElement('img')
        image.className = 'rz-entity-thumbnail__image'
        image.loading = 'lazy'
        image.alt = this.thumbnailData.alt || ''
        if (this.thumbnailData.width) {
            image.width = this.thumbnailData.width
        }
        if (this.thumbnailData.height) {
            image.height = this.thumbnailData.height
        }
        image.src = this.thumbnailData.url
        this.replaceChildren(image)

        if (title) {
            this.setAttribute('title', title)
        }
    }
}
