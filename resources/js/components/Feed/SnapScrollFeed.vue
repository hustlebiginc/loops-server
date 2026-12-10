<template>
    <div
        class="scroll-container"
        :class="{ 'mobile-navbar-padding': isMobileView }"
        style="scroll-snap-type: y mandatory"
        @scroll="handleScroll"
        ref="scrollContainerRef"
    >
        <div v-if="isLoading" class="snap-item">
            <component :is="loadingComponent" v-bind="loadingProps" />
        </div>

        <div v-else-if="error" class="snap-item">
            <component
                :is="errorComponent"
                :error="error"
                :retryAction="refetch"
                v-bind="errorProps"
            />
        </div>

        <template v-else>
            <template
                v-for="(group, groupIdx) in data?.pages"
                :key="group.meta?.next_cursor || groupIdx"
            >
                <div
                    v-for="(item, itemIdx) in group.data"
                    :key="getItemKey ? getItemKey(item) : item.id"
                    class="snap-item"
                    :data-index="getGlobalIndex(groupIdx, itemIdx)"
                >
                    <component
                        :is="itemComponent"
                        :ref="(el) => setItemRef(el, getGlobalIndex(groupIdx, itemIdx))"
                        v-bind="getItemProps(item, getGlobalIndex(groupIdx, itemIdx))"
                        @interaction="handleFirstInteraction"
                    />
                </div>
            </template>
        </template>

        <div v-if="hasNextPage && !isFetchingNextPage" class="snap-item">
            <component :is="loadingComponent" v-bind="loadingProps" />
        </div>
    </div>
</template>

<script setup>
import { ref, computed, onMounted, onUnmounted, shallowRef, markRaw, nextTick, watch } from 'vue'
import { useSnapScroll } from '~/composables/useSnapScroll'
import { useFeedInteraction } from '~/composables/useFeedInteraction'

const props = defineProps({
    feedData: {
        type: Object,
        required: true
    },

    itemComponent: {
        type: [Object, String],
        required: true
    },
    loadingComponent: {
        type: [Object, String],
        default: 'LoadingSpinner'
    },
    errorComponent: {
        type: [Object, String],
        default: 'ErrorDisplay'
    },

    getItemProps: {
        type: Function,
        required: true
    },
    loadingProps: {
        type: Object,
        default: () => ({})
    },
    errorProps: {
        type: Object,
        default: () => ({})
    },

    getItemKey: {
        type: Function,
        default: null
    },
    autoPlay: {
        type: Boolean,
        default: true
    },
    scrollThreshold: {
        type: Number,
        default: 1.5
    },
    snapSensitivity: {
        type: Number,
        default: 50
    },

    onItemVisible: {
        type: Function,
        default: null
    },
    onItemHidden: {
        type: Function,
        default: null
    }
})

const emit = defineEmits(['item-visible', 'item-hidden', 'interaction'])

const { data, error, fetchNextPage, hasNextPage, isFetchingNextPage, isLoading, refetch } =
    props.feedData

const scrollContainerRef = ref(null)
const itemRefs = shallowRef({})
const currentItemIndex = ref(0)
const isChangingItem = ref(false)
const lastActionTime = ref(0)
const isMobileView = ref(false)

const scrollState = markRaw({
    isScrolling: false,
    scrollTimeout: null,
    lastScrollTop: 0,
    targetScrollTop: null,
    isAnimating: false
})

const totalItems = computed(() => {
    if (isLoading.value || !data.value?.pages) return 0
    return data.value.pages.reduce((acc, page) => acc + (page?.data?.length || 0), 0)
})

const { hasInteracted, requiresInteraction, handleFirstInteraction } = useFeedInteraction()

// The index of the item the last change activated. Scroll changes that arrive while a
// change holds the lock are dropped, so the lock's release compares against this to
// catch up with where the user has scrolled since.
let activeIndex = -1

// Where the feed has come to rest: a snap scroll sets currentItemIndex to its target
// before it animates; otherwise the scroll position decides, as in handleScroll.
const settledIndex = () => {
    const container = scrollContainerRef.value
    if (scrollState.isAnimating || isProgrammaticScroll.value || !container?.clientHeight) {
        return currentItemIndex.value
    }
    return Math.round(container.scrollTop / container.clientHeight)
}

// How long an item change waits for its video to start before releasing the lock. The
// attempt carries on after this, but a play() that never settles can't freeze the feed.
const AUTOPLAY_LOCK_TIMEOUT_MS = 12000

// Activates the item the feed has settled on, if a dropped change left another active.
const catchUp = () => {
    if (isChangingItem.value) return
    const target = settledIndex()
    if (target !== activeIndex && target >= 0 && target < totalItems.value) {
        currentItemIndex.value = target
        handleItemChange(target, activeIndex)
    }
}

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms))

// Ends the current change's wait for its video early, once the user scrolls on.
let interruptAutoPlay = null

const autoPlayItem = async (item, index) => {
    const maxAttempts = 3

    for (let attempt = 1; attempt <= maxAttempts; attempt++) {
        // Stop once the user has moved on: a late play() would start an off-screen video.
        if (settledIndex() !== index) return

        try {
            await item.play()
            return
        } catch (error) {
            if (attempt >= maxAttempts) {
                console.error(`Failed to play video ${index} after ${maxAttempts} attempts:`, error)
            } else {
                await sleep(100 * attempt)
            }
        }
    }
}

const handleItemChange = async (newIndex, oldIndex) => {
    if (newIndex === oldIndex) return
    if (isChangingItem.value) {
        // Dropped for now; the change in progress catches up when it releases the lock.
        interruptAutoPlay?.()
        return
    }

    isChangingItem.value = true
    const now = Date.now()

    if (now - lastActionTime.value < 300) {
        isChangingItem.value = false
        // Check again once the window has passed, so a catch-up landing here isn't lost.
        setTimeout(catchUp, 300 - (now - lastActionTime.value))
        return
    }

    lastActionTime.value = now
    activeIndex = newIndex

    try {
        if (oldIndex >= 0 && oldIndex < totalItems.value) {
            const oldItem = itemRefs.value[oldIndex]

            if (!oldItem) {
                console.warn(`[SnapScrollFeed] Could not find ref for index: ${oldIndex}`)
            } else {
                if (typeof oldItem.onHidden === 'function') {
                    oldItem.onHidden()
                } else if (typeof oldItem.pause === 'function') {
                    oldItem.pause()
                }
            }

            if (oldItem && typeof oldItem.cleanup === 'function') {
                oldItem.cleanup()
            }

            if (props.onItemHidden) {
                props.onItemHidden(oldIndex)
            }
            emit('item-hidden', oldIndex)
        }

        await new Promise((resolve) => setTimeout(resolve, 100))

        if (newIndex >= 0 && newIndex < totalItems.value) {
            const newItem = itemRefs.value[newIndex]

            if (newItem) {
                if (typeof newItem.onVisible === 'function') {
                    newItem.onVisible()
                }

                if (typeof newItem.preload === 'function') {
                    await newItem.preload()
                }

                if (props.autoPlay && typeof newItem.play === 'function') {
                    await Promise.race([
                        autoPlayItem(newItem, newIndex),
                        sleep(AUTOPLAY_LOCK_TIMEOUT_MS),
                        new Promise((resolve) => (interruptAutoPlay = resolve))
                    ])
                    interruptAutoPlay = null
                }

                if (props.onItemVisible) {
                    props.onItemVisible(newIndex)
                }
                emit('item-visible', newIndex)
            }
        }
    } finally {
        setTimeout(() => {
            isChangingItem.value = false
            catchUp()
        }, 200)
    }
}

const {
    handleWheel,
    handleTouch,
    updateCurrentItem,
    enableSnapScroll,
    disableSnapScroll,
    scrollToIndex,
    isProgrammaticScroll
} = useSnapScroll({
    containerRef: scrollContainerRef,
    totalItems: totalItems,
    currentIndex: currentItemIndex,
    sensitivity: props.snapSensitivity,
    onItemChange: handleItemChange
})

const getGlobalIndex = (pageIndex, itemIndex) => {
    let total = 0
    if (!data.value?.pages) return 0

    for (let i = 0; i < pageIndex; i++) {
        total += data.value.pages[i]?.data?.length || 0
    }
    return total + itemIndex
}

const setItemRef = (el, index) => {
    if (el) {
        itemRefs.value[index] = el
    } else {
        delete itemRefs.value[index]
    }
}

let scrollDebounceTimer = null
let lastScrollTime = 0

const handleScroll = (e) => {
    if (!scrollContainerRef.value) {
        return
    }

    if (isProgrammaticScroll.value) {
        return
    }

    const now = Date.now()
    const timeSinceLastScroll = now - lastScrollTime
    lastScrollTime = now

    if (scrollDebounceTimer) {
        clearTimeout(scrollDebounceTimer)
    }

    const scrollTop = scrollContainerRef.value.scrollTop
    const scrollDelta = Math.abs(scrollTop - scrollState.lastScrollTop)

    if (scrollDelta > 50 && timeSinceLastScroll < 200) {
        hideItemUI()
    }

    scrollState.lastScrollTop = scrollTop

    scrollDebounceTimer = setTimeout(() => {
        if (scrollState.isAnimating || isProgrammaticScroll.value) {
            return
        }

        const containerHeight = scrollContainerRef.value?.clientHeight || 0
        const currentScrollTop = scrollContainerRef.value?.scrollTop || 0
        const calculatedIndex = Math.round(currentScrollTop / containerHeight)

        if (
            calculatedIndex !== currentItemIndex.value &&
            calculatedIndex >= 0 &&
            calculatedIndex < totalItems.value &&
            !isChangingItem.value
        ) {
            const oldIndex = currentItemIndex.value
            currentItemIndex.value = calculatedIndex
            handleItemChange(calculatedIndex, oldIndex)
        } else if (isChangingItem.value && calculatedIndex !== currentItemIndex.value) {
            // Dropped for now; the change in progress catches up when it releases the lock.
            interruptAutoPlay?.()
        }

        checkLoadMore()
    }, 100)
}

const hideItemUI = () => {
    const visibleIndexes = getVisibleItemIndexes()
    visibleIndexes.forEach((index) => {
        const item = itemRefs.value[index]
        if (item && typeof item.hideUI === 'function') {
            try {
                item.hideUI()
            } catch (err) {
                console.warn('Failed to hide UI:', err)
            }
        }
    })
}

const getVisibleItemIndexes = () => {
    if (!scrollContainerRef.value) return []

    const containerHeight = scrollContainerRef.value.clientHeight
    const scrollTop = scrollContainerRef.value.scrollTop

    const currentIndex = Math.round(scrollTop / containerHeight)

    const indexes = []
    if (currentIndex > 0) indexes.push(currentIndex - 1)
    indexes.push(currentIndex)
    if (currentIndex < totalItems.value - 1) indexes.push(currentIndex + 1)

    return indexes
}

const checkLoadMore = () => {
    if (!scrollContainerRef.value || !hasNextPage.value || isFetchingNextPage.value) return

    const scrollHeight = scrollContainerRef.value.scrollHeight
    const scrollPos = scrollContainerRef.value.scrollTop + scrollContainerRef.value.clientHeight
    const viewportHeight = scrollContainerRef.value.clientHeight
    const threshold = viewportHeight * props.scrollThreshold

    if (scrollHeight - scrollPos < threshold && scrollPos > 0) {
        fetchNextPage()
    }
}

const checkMobileView = () => {
    isMobileView.value = window.innerWidth < 768
}

let dataWatcher = null
onMounted(async () => {
    if (!scrollContainerRef.value) return

    checkMobileView()
    window.addEventListener('resize', checkMobileView)

    scrollContainerRef.value.addEventListener('scroll', handleScroll, {
        passive: true
    })

    const cleanupWheel = handleWheel(scrollContainerRef.value)
    const cleanupTouch = handleTouch(scrollContainerRef.value)

    dataWatcher = computed(() => data.value?.pages?.[0]?.data?.[0])

    const stopWatcher = watch(
        dataWatcher,
        async (newData) => {
            if (newData && totalItems.value > 0) {
                await nextTick()
                setTimeout(() => {
                    if (currentItemIndex.value === 0) {
                        handleItemChange(0, -1)
                    }
                }, 500)
                stopWatcher()
            }
        },
        { immediate: true }
    )

    scrollContainerRef.value._cleanupWheel = cleanupWheel
    scrollContainerRef.value._cleanupTouch = cleanupTouch
})

onUnmounted(() => {
    window.removeEventListener('resize', checkMobileView)

    if (scrollDebounceTimer) {
        clearTimeout(scrollDebounceTimer)
    }

    if (scrollState.scrollTimeout) {
        clearTimeout(scrollState.scrollTimeout)
    }

    const currentItem = itemRefs.value[currentItemIndex.value]
    if (currentItem && typeof currentItem.onHidden === 'function') {
        currentItem.onHidden()
    }

    Object.values(itemRefs.value).forEach((item) => {
        if (item && typeof item.cleanup === 'function') {
            item.cleanup()
        }
    })

    if (scrollContainerRef.value) {
        if (scrollContainerRef.value._cleanupWheel) {
            scrollContainerRef.value._cleanupWheel()
        }
        if (scrollContainerRef.value._cleanupTouch) {
            scrollContainerRef.value._cleanupTouch()
        }
    }

    itemRefs.value = {}
})

defineExpose({
    scrollToItem: (index) => {
        if (!scrollContainerRef.value || index < 0 || index >= totalItems.value) return

        scrollToIndex(index)
    },
    getCurrentItemIndex: () => currentItemIndex.value,
    refresh: refetch,
    enableSnapScroll,
    disableSnapScroll
})
</script>

<style scoped>
.scroll-container {
    height: 100dvh;
    overflow-y: auto;
    overflow-x: hidden;
    position: relative;
    width: 100%;
    scroll-snap-type: y mandatory;
    -webkit-overflow-scrolling: touch;
    scrollbar-width: none;
    -ms-overflow-style: none;
    will-change: scroll-position;
    transform: translateZ(0);
    overscroll-behavior-y: contain;
}

@media (max-width: 767px) {
    .scroll-container.mobile-navbar-padding {
        height: calc(100dvh - 80px);
    }
}

@supports (-webkit-touch-callout: none) {
    .scroll-container {
        height: 100vh;
        height: -webkit-fill-available;
        height: 100dvh;
        padding-top: env(safe-area-inset-top);
        padding-bottom: env(safe-area-inset-bottom);
    }

    @media (max-width: 767px) {
        .scroll-container.mobile-navbar-padding {
            height: calc(100dvh - 80px);
            padding-bottom: calc(env(safe-area-inset-bottom));
        }
    }
}

.scroll-container::-webkit-scrollbar {
    display: none;
}

.snap-item {
    height: 100vh;
    height: 100dvh;
    width: 100%;
    scroll-snap-align: start;
    scroll-snap-stop: always;
    display: flex;
    justify-content: center;
    align-items: center;
    contain: layout style paint;
    position: relative;
}

@media (max-width: 767px) {
    .mobile-navbar-padding .snap-item {
        height: calc(100dvh - 80px);
    }
}

@media (hover: none) and (pointer: coarse) {
    .scroll-container {
        scroll-snap-type: y mandatory;
        -webkit-scroll-snap-type: y mandatory;
        scroll-behavior: auto;
    }

    .snap-item {
        scroll-snap-align: center;
        -webkit-scroll-snap-align: center;
    }
}

@supports (-webkit-touch-callout: none) {
    .scroll-container {
        -webkit-scroll-snap-type: y mandatory;
        -webkit-scroll-snap-points-y: repeat(100dvh);
    }

    .snap-item {
        height: 100vh;
        height: 100dvh;
    }

    @media (max-width: 767px) {
        .scroll-container.mobile-navbar-padding .snap-item {
            height: calc(100dvh - 80px);
        }
    }
}
</style>
