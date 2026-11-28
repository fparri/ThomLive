export function createScoreExplanation({ t, formatDecimal, escapeHtml, joinClasses }) {
  function finiteNumber(value) {
    if (value === null || value === undefined || value === '') return null;
    const numeric = Number(value);
    return Number.isFinite(numeric) ? numeric : null;
  }

  function scorePointsText(value) {
    const points = finiteNumber(value);
    if (points === null) return t('scoreExplanation.notApplied', {}, 'non applicato');
    const decimals = Math.abs(points % 1) > 0.001 ? 1 : 0;
    const formatted = formatDecimal(Math.abs(points), decimals);
    if (points > 0) return `+${formatted}`;
    if (points < 0) return `−${formatted}`;
    return '0';
  }

  function fallbackCurrentScoreBreakdown(place = {}) {
    const thom = finiteNumber(place.thom);
    const apparent = finiteNumber(place.apparentTempC);
    const wind = finiteNumber(place.windSpeed);
    const cloud = finiteNumber(place.cloudCover);
    // L'indice Thom è il dato fondamentale della formula: senza di esso
    // non possiamo ricostruire una spiegazione affidabile da una vecchia cache.
    if (thom === null) return null;
    let rawScore = 100;
    const factors = [];

    const thomPoints = Number.isFinite(thom) ? -Math.max(0, thom - 19.5) * 6.6 : null;
    if (Number.isFinite(thomPoints)) rawScore += thomPoints;
    factors.push({
      key: 'thom',
      state: !Number.isFinite(thom) ? 'unavailable' : (Number.isFinite(thomPoints) && thomPoints < 0 ? 'penalty' : 'neutral'),
      value: Number.isFinite(thom) ? thom : null,
      unit: 'index',
      points: Number.isFinite(thomPoints) ? Math.round(thomPoints * 10) / 10 : null,
      available: Number.isFinite(thom),
    });

    let apparentPoints = null;
    let apparentState = 'unavailable';
    if (Number.isFinite(apparent)) {
      apparentPoints = 0;
      apparentState = 'neutral';
      if (apparent > 27) {
        apparentPoints = -(apparent - 27) * 2;
        apparentState = 'hot';
      } else if (apparent < 18) {
        apparentPoints = (18 - apparent) * 0.5;
        apparentState = 'cool';
      }
      rawScore += apparentPoints;
    }
    factors.push({
      key: 'apparentTemperature', state: apparentState, value: Number.isFinite(apparent) ? apparent : null,
      unit: 'celsius', points: Number.isFinite(apparentPoints) ? Math.round(apparentPoints * 10) / 10 : null,
      available: Number.isFinite(apparent),
    });

    let windPoints = null;
    let windState = 'unavailable';
    if (Number.isFinite(wind)) {
      windPoints = 0;
      windState = 'neutral';
      if (wind >= 5 && wind <= 18) {
        windPoints = 5;
        windState = 'favorable';
      } else if (wind > 28) {
        windPoints = -Math.min(12, (wind - 28) * 0.8);
        windState = 'strong';
      }
      rawScore += windPoints;
    }
    factors.push({
      key: 'wind', state: windState, value: Number.isFinite(wind) ? wind : null,
      unit: 'kmh', points: Number.isFinite(windPoints) ? Math.round(windPoints * 10) / 10 : null,
      available: Number.isFinite(wind),
    });

    let cloudPoints = null;
    let cloudState = 'unavailable';
    if (Number.isFinite(cloud)) {
      cloudPoints = cloud >= 25 && cloud <= 70 && Number.isFinite(thom) && thom >= 23 ? 3 : 0;
      cloudState = cloudPoints > 0 ? 'favorable' : 'neutral';
      rawScore += cloudPoints;
    }
    factors.push({
      key: 'cloudCover', state: cloudState, value: Number.isFinite(cloud) ? cloud : null,
      unit: 'percent', points: Number.isFinite(cloudPoints) ? cloudPoints : null,
      available: Number.isFinite(cloud),
    });

    // Il punteggio corrente della v72 non applicava la probabilità di pioggia:
    // la mostriamo come dato non applicato, senza ricostruire una penalità diversa.
    factors.push({
      key: 'precipitationProbability', state: 'unavailable', value: null,
      unit: 'percent', points: null, available: false,
    });

    const computedScore = Math.max(0, Math.min(100, Math.round(rawScore)));
    const explicitScore = finiteNumber(place.comfortScore ?? place.heatResilienceScore);
    return {
      formulaVersion: 'thomlive-current-v1',
      baseScore: 100,
      rawScore: Math.round(rawScore * 10) / 10,
      score: Number.isFinite(explicitScore) ? Math.round(explicitScore) : computedScore,
      clamped: computedScore !== Math.round(rawScore),
      factors,
    };
  }

  function currentScoreBreakdown(place = {}) {
    const breakdown = place?.comfortBreakdown;
    if (breakdown && Array.isArray(breakdown.factors)) return breakdown;
    return fallbackCurrentScoreBreakdown(place);
  }

  function fallback24hScoreBreakdown(place = {}) {
    const summary = place?.best24h || {};
    const avgScore = finiteNumber(summary.avgComfortScore ?? place.avgComfortScore24h);
    const goodHours = finiteNumber(summary.goodHours ?? place.goodHours);
    const hours = finiteNumber(summary.hours ?? 24);
    const worstScore = finiteNumber(summary.worstComfortScore ?? place.worstComfortScore24h);
    if ([avgScore, goodHours, hours, worstScore].some((value) => value === null) || hours <= 0) return null;

    const averagePoints = avgScore * 0.60;
    const goodHoursPoints = (goodHours / hours) * 25;
    const worstHourPoints = worstScore * 0.15;
    const rawScore = averagePoints + goodHoursPoints + worstHourPoints;
    const explicitScore = finiteNumber(place.best24hScore ?? summary.score);
    return {
      formulaVersion: 'thomlive-24h-v1',
      rawScore: Math.round(rawScore * 10) / 10,
      score: Number.isFinite(explicitScore) ? Math.round(explicitScore) : Math.max(0, Math.min(100, Math.round(rawScore))),
      clamped: false,
      components: [
        { key: 'averageComfort', sourceValue: Math.round(avgScore * 10) / 10, weight: 0.60, points: Math.round(averagePoints * 10) / 10 },
        { key: 'goodHours', sourceValue: Math.round(goodHours), hours: Math.round(hours), weight: 25, points: Math.round(goodHoursPoints * 10) / 10 },
        { key: 'worstHour', sourceValue: Math.round(worstScore * 10) / 10, weight: 0.15, points: Math.round(worstHourPoints * 10) / 10 },
      ],
    };
  }

  function score24hBreakdown(place = {}) {
    const breakdown = place?.best24hBreakdown || place?.best24h?.breakdown;
    if (breakdown && Array.isArray(breakdown.components)) return breakdown;
    return fallback24hScoreBreakdown(place);
  }

  function scoreFactorLabel(key) {
    const labels = {
      thom: t('scoreExplanation.factors.thom', {}, 'Indice Thom'),
      apparentTemperature: t('scoreExplanation.factors.apparentTemperature', {}, 'Temperatura percepita'),
      wind: t('scoreExplanation.factors.wind', {}, 'Vento'),
      cloudCover: t('scoreExplanation.factors.cloudCover', {}, 'Nuvolosità'),
      precipitationProbability: t('scoreExplanation.factors.precipitationProbability', {}, 'Rischio pioggia'),
    };
    return labels[key] || key;
  }

  function scoreFactorDescription(factor = {}) {
    const value = finiteNumber(factor.value);
    const formatted = value !== null ? formatDecimal(value, 1) : '—';
    const key = String(factor.key || '');
    const stateKey = String(factor.state || 'neutral');
    const descriptions = {
      thom: {
        penalty: t('scoreExplanation.descriptions.thomPenalty', { value: formatted }, 'Thom {value}: −6,6 punti per ogni unità oltre 19,5.'),
        neutral: t('scoreExplanation.descriptions.thomNeutral', { value: formatted }, 'Thom {value}: nessuna penalità fino a 19,5.'),
        unavailable: t('scoreExplanation.descriptions.unavailable', {}, 'Dato non disponibile e non applicato.'),
      },
      apparentTemperature: {
        hot: t('scoreExplanation.descriptions.apparentHot', { value: formatted }, '{value} °C percepiti: −2 punti per ogni grado oltre 27 °C.'),
        cool: t('scoreExplanation.descriptions.apparentCool', { value: formatted }, '{value} °C percepiti: +0,5 punti per ogni grado sotto 18 °C.'),
        neutral: t('scoreExplanation.descriptions.apparentNeutral', { value: formatted }, '{value} °C percepiti: nessuna modifica tra 18 e 27 °C.'),
        unavailable: t('scoreExplanation.descriptions.unavailable', {}, 'Dato non disponibile e non applicato.'),
      },
      wind: {
        favorable: t('scoreExplanation.descriptions.windFavorable', { value: formatted }, '{value} km/h: +5 punti tra 5 e 18 km/h.'),
        strong: t('scoreExplanation.descriptions.windStrong', { value: formatted }, '{value} km/h: −0,8 punti per ogni km/h oltre 28, fino a −12.'),
        neutral: t('scoreExplanation.descriptions.windNeutral', { value: formatted }, '{value} km/h: vento fuori dalla fascia bonus, senza penalità.'),
        unavailable: t('scoreExplanation.descriptions.unavailable', {}, 'Dato non disponibile e non applicato.'),
      },
      cloudCover: {
        favorable: t('scoreExplanation.descriptions.cloudFavorable', { value: formatted }, '{value}%: +3 punti tra 25% e 70% quando il Thom è almeno 23.'),
        neutral: t('scoreExplanation.descriptions.cloudNeutral', { value: formatted }, '{value}%: nessuna modifica allo score.'),
        unavailable: t('scoreExplanation.descriptions.unavailable', {}, 'Dato non disponibile e non applicato.'),
      },
      precipitationProbability: {
        penalty: t('scoreExplanation.descriptions.rainPenalty', { value: formatted }, '{value}%: −0,18 punti per ogni punto percentuale, fino a −18.'),
        neutral: t('scoreExplanation.descriptions.rainNeutral', { value: formatted }, '{value}%: nessuna penalità rilevante.'),
        unavailable: t('scoreExplanation.descriptions.rainUnavailable', {}, 'Probabilità oraria non applicata allo score corrente.'),
      },
    };
    return descriptions[key]?.[stateKey]
      || descriptions[key]?.neutral
      || t('scoreExplanation.descriptions.unavailable', {}, 'Dato non disponibile e non applicato.');
  }

  function currentScoreExplanationHtml(place = {}) {
    const breakdown = currentScoreBreakdown(place);
    if (!breakdown || !Array.isArray(breakdown.factors)) return '';
    const score = finiteNumber(breakdown.score);
    const rawScore = finiteNumber(breakdown.rawScore);
    const baseScore = finiteNumber(breakdown.baseScore ?? 100);
    const rows = breakdown.factors.map((factor) => {
      const points = finiteNumber(factor.points);
      const impact = points === null ? 'unavailable' : points > 0 ? 'positive' : points < 0 ? 'negative' : 'neutral';
      return `<li class="score-factor score-factor-${impact}">
        <span class="score-factor-copy"><strong>${escapeHtml(scoreFactorLabel(factor.key))}</strong><small>${escapeHtml(scoreFactorDescription(factor))}</small></span>
        <span class="score-factor-points">${escapeHtml(scorePointsText(factor.points))}</span>
      </li>`;
    }).join('');
    const rawText = rawScore !== null ? formatDecimal(rawScore, 1) : '—';
    const scoreText = score !== null ? String(Math.round(score)) : '—';
    return `<div class="score-explanation-head">
        <strong>${escapeHtml(t('scoreExplanation.titleCurrent', {}, 'Come nasce l’Indice ThomLive'))}</strong>
        <p>${escapeHtml(t('scoreExplanation.introCurrent', {}, 'Si parte da 100. Ogni fattore aggiunge o sottrae punti; i contributi mostrati sono arrotondati a un decimale.'))}</p>
      </div>
      <div class="score-base-row"><span>${escapeHtml(t('scoreExplanation.base', {}, 'Punteggio di partenza'))}</span><strong>${escapeHtml(baseScore !== null ? String(Math.round(baseScore)) : '100')}</strong></div>
      <ul class="score-factor-list">${rows}</ul>
      <div class="score-total-row"><span>${escapeHtml(t('scoreExplanation.rawTotal', {}, 'Totale prima del limite 0–100'))}</span><strong>${escapeHtml(rawText)} → ${escapeHtml(scoreText)}</strong></div>
      <p class="score-disclaimer">${escapeHtml(t('scoreExplanation.disclaimer', {}, 'È un indice comparativo ThomLive, non una misura sanitaria né un’allerta ufficiale.'))}</p>`;
  }

  function score24hComponentLabel(key) {
    const labels = {
      averageComfort: t('scoreExplanation.components.averageComfort', {}, 'Media degli score orari'),
      goodHours: t('scoreExplanation.components.goodHours', {}, 'Ore favorevoli'),
      worstHour: t('scoreExplanation.components.worstHour', {}, 'Tenuta nell’ora peggiore'),
    };
    return labels[key] || key;
  }

  function score24hComponentDescription(component = {}) {
    const value = finiteNumber(component.sourceValue);
    if (component.key === 'averageComfort') {
      return t('scoreExplanation.componentDescriptions.averageComfort', { value: value !== null ? formatDecimal(value, 1) : '—' }, 'Media {value}, considerata per il 60%.');
    }
    if (component.key === 'goodHours') {
      return t('scoreExplanation.componentDescriptions.goodHours', {
        value: value !== null ? Math.round(value) : '—',
        hours: finiteNumber(component.hours) !== null ? Math.round(finiteNumber(component.hours)) : 24,
      }, '{value} ore su {hours}, fino a 25 punti.');
    }
    if (component.key === 'worstHour') {
      return t('scoreExplanation.componentDescriptions.worstHour', { value: value !== null ? formatDecimal(value, 1) : '—' }, 'Score minimo {value}, considerato per il 15% per premiare la stabilità.');
    }
    return '';
  }

  function score24hExplanationHtml(place = {}) {
    const breakdown = score24hBreakdown(place);
    if (!breakdown || !Array.isArray(breakdown.components)) return '';
    const rows = breakdown.components.map((component) => `<li class="score-factor score-factor-positive">
        <span class="score-factor-copy"><strong>${escapeHtml(score24hComponentLabel(component.key))}</strong><small>${escapeHtml(score24hComponentDescription(component))}</small></span>
        <span class="score-factor-points">${escapeHtml(scorePointsText(component.points))}</span>
      </li>`).join('');
    const rawScore = finiteNumber(breakdown.rawScore);
    const score = finiteNumber(breakdown.score);
    return `<div class="score-explanation-head">
        <strong>${escapeHtml(t('scoreExplanation.title24h', {}, 'Come nasce lo score delle 24 ore'))}</strong>
        <p>${escapeHtml(t('scoreExplanation.intro24h', {}, 'Lo score 24h combina comfort medio, ore favorevoli e tenuta nell’ora peggiore; i contributi mostrati sono arrotondati a un decimale.'))}</p>
      </div>
      <ul class="score-factor-list score-component-list">${rows}</ul>
      <div class="score-total-row"><span>${escapeHtml(t('scoreExplanation.finalTotal', {}, 'Score 24h finale'))}</span><strong>${escapeHtml(rawScore !== null ? formatDecimal(rawScore, 1) : '—')} → ${escapeHtml(score !== null ? String(Math.round(score)) : '—')}</strong></div>
      <p class="score-disclaimer">${escapeHtml(t('scoreExplanation.disclaimer', {}, 'È un indice comparativo ThomLive, non una misura sanitaria né un’allerta ufficiale.'))}</p>`;
  }

  function updateScoreExplainer(details, place, filter = 'all') {
    if (!details) return;
    if (!place) {
      details.hidden = true;
      details.open = false;
      return;
    }
    const is24h = filter === 'best-24h';
    const html = is24h ? score24hExplanationHtml(place) : currentScoreExplanationHtml(place);
    const summary = details.querySelector('summary');
    const content = details.querySelector('.score-explanation');
    if (!html || !summary || !content) {
      details.hidden = true;
      details.open = false;
      return;
    }
    details.hidden = false;
    summary.textContent = is24h
      ? t('scoreExplanation.toggle24h', {}, 'Come nasce lo score 24h?')
      : t('scoreExplanation.toggleCurrent', {}, 'Perché questo punteggio?');
    content.innerHTML = html;
  }

  function scoreExplainerHtml(place, filter = 'all', className = '') {
    const is24h = filter === 'best-24h';
    const html = is24h ? score24hExplanationHtml(place) : currentScoreExplanationHtml(place);
    if (!html) return '';
    const toggle = is24h
      ? t('scoreExplanation.toggle24h', {}, 'Come nasce lo score 24h?')
      : t('scoreExplanation.toggleCurrent', {}, 'Perché questo punteggio?');
    return `<details class="${escapeHtml(joinClasses('score-explainer', className))}"><summary>${escapeHtml(toggle)}</summary><div class="score-explanation">${html}</div></details>`;
  }

  return {
    currentScoreBreakdown,
    score24hBreakdown,
    scoreExplainerHtml,
    updateScoreExplainer,
  };
}
