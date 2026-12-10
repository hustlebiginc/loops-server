// Stops the browser from turning a quick tap on a <video> into an emulated click.
//
// The feed players handle taps in their own touchend handler, and the container's
// click handler would otherwise run a second time for the same tap (pausing and
// then immediately resuming on mobile). Video.js did this for every tech element
// (Component#emitTapEvents), so the rules below match it: one finger, no more than
// 10px of movement, under 200ms, and only for touches on the video element itself,
// so taps on overlay buttons still produce their click.
const TAP_MOVEMENT_THRESHOLD = 10
const TAP_TIME_THRESHOLD = 200

export function useTapClickGuard(el, { signal } = {}) {
    let firstTouch = null
    let touchStart = 0
    let couldBeTap = false

    el.addEventListener(
        'touchstart',
        (event) => {
            if (event.touches.length === 1) {
                firstTouch = { pageX: event.touches[0].pageX, pageY: event.touches[0].pageY }
                touchStart = performance.now()
                couldBeTap = true
            }
        },
        { signal, passive: true }
    )

    el.addEventListener(
        'touchmove',
        (event) => {
            if (event.touches.length > 1) {
                couldBeTap = false
            } else if (firstTouch) {
                const xdiff = event.touches[0].pageX - firstTouch.pageX
                const ydiff = event.touches[0].pageY - firstTouch.pageY
                if (Math.sqrt(xdiff * xdiff + ydiff * ydiff) > TAP_MOVEMENT_THRESHOLD) {
                    couldBeTap = false
                }
            }
        },
        { signal, passive: true }
    )

    el.addEventListener(
        'touchcancel',
        () => {
            couldBeTap = false
        },
        { signal }
    )

    el.addEventListener(
        'touchend',
        (event) => {
            firstTouch = null
            if (couldBeTap && performance.now() - touchStart < TAP_TIME_THRESHOLD) {
                event.preventDefault()
            }
        },
        { signal }
    )
}
