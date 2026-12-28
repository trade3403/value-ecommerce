export function nextCampaignProgressPayload(session, pending, positionMs, state) {
  if (pending) {
    return { ...pending }
  }

  return {
    session_key: session.session_key,
    playback_token: session.playback_token,
    position_ms: positionMs,
    sequence: Number(session.last_sequence || 0) + 1,
    state
  }
}

export function restoreCampaignWatchState(session) {
  return {
    last_sequence: Number(session?.last_sequence || 0),
    last_position_ms: Number(session?.last_position_ms || 0),
    valid_watch_ms: Number(session?.valid_watch_ms || 0),
    ready: session?.state === 'ready' || session?.can_claim === true
  }
}

export function boundCancelTarget(currentSession, boundKey, boundGeneration, currentGeneration) {
  return {
    session_key: boundKey || currentSession?.session_key || null,
    generation: boundGeneration ?? currentGeneration
  }
}
