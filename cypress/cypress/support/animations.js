/**
 * Assertion (for `.should()`) that the elements' own animations, such as the
 * enter animation of a dialog, are over. Animations of their descendants (a
 * spinner) are not waited for.
 */
export function animationsOver($el) {
    const running = $el
        .toArray()
        .flatMap(el => el.getAnimations())
        .filter(animation => animation.playState !== 'finished');

    expect(running, 'running animations').to.have.length(0);
}
