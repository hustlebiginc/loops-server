<template>
    <FeedLayout>
        <SnapScrollFeed
            key="local-feed"
            :feed-data="feedData"
            :item-component="VideoPlayer"
            :get-item-props="getVideoProps"
            :get-item-key="getVideoKey"
            :auto-play="hasInteracted"
            :scroll-threshold="1.5"
            :snap-sensitivity="50"
            @item-visible="onVideoVisible"
            @item-hidden="onVideoHidden"
            @interaction="onUserInteraction"
        />
        <HideCommentConfirmModal />
    </FeedLayout>
</template>

<script setup>
import { inject, computed } from 'vue'
import { useFeed } from '~/composables/useFeed'
import { usePublicFeed } from '~/composables/usePublicFeed'
import { useFeedInteraction } from '~/composables/useFeedInteraction'
import FeedLayout from '~/layouts/FeedLayout.vue'
import SnapScrollFeed from '~/components/Feed/SnapScrollFeed.vue'
import VideoPlayer from '~/components/Feed/VideoPlayer.vue'

const authStore = inject('authStore')

const { hasInteracted, handleFirstInteraction, globalMuted } = useFeedInteraction()

// Vue Query hooks must run during setup, so both feeds are created here and the
// auth state only decides which one fetches and is shown.
const isAuthenticated = computed(() => authStore.authenticated)
const privateFeed = useFeed({ enabled: isAuthenticated })
const publicFeed = usePublicFeed({ enabled: computed(() => !isAuthenticated.value) })

const feedData = computed(() => (isAuthenticated.value ? privateFeed : publicFeed))

const getVideoProps = (post, index) => ({
    'video-id': post.id,
    'video-url': post.media.src_url,
    'share-url': post.url,
    'profile-id': post.account.id,
    username: post.account.username,
    'profile-image': post.account.avatar,
    coauthors: post.coauthors || [],
    caption: post.caption,
    hashtags: post.tags,
    mentions: post.mentions,
    likes: post.likes,
    hasLiked: post.has_liked,
    hasBookmarked: post.has_bookmarked,
    bookmarks: post.bookmarks,
    shares: post.shares,
    comments: [],
    canComment: post.permissions?.can_comment,
    'comment-count': post.comments,
    index: index,
    isSensitive: post?.is_sensitive,
    altText: post?.media.alt_text,
    autoPlay: hasInteracted.value,
    muted: globalMuted.value
})

const getVideoKey = (post) => post.id

const onVideoVisible = (index) => {}

const onVideoHidden = (index) => {}

const onUserInteraction = () => {
    handleFirstInteraction()
}
</script>
