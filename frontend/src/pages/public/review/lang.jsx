import { createContext, useCallback, useContext, useEffect, useMemo, useState } from 'react'

export const LANGS = [['en', 'English'], ['mr', 'मराठी'], ['hi', 'हिन्दी']]

const S = {
  en: {
    findTitle: 'Where did you visit?', findText: 'Pick the place first, then share your experience. No app and no account needed here.',
    useLocation: 'Find places near me', whyLocation: 'Your location is used once, to list the places around you. We do not save it.',
    locating: 'Looking around you…', or: 'or search by name', searchPlaceholder: 'Name, city, area or code',
    denied: 'Location is switched off for this page. Search for the place by name instead.', noGps: 'We could not get your location. Search for the place by name instead.',
    poor: 'Your location is not exact right now, so check the name carefully or search for it.', none: 'No registered place was found near you. Search for it by name.',
    nothing: 'No place found for “{q}”. Check the spelling or try the city.', nearYou: 'Near you', results: 'Search results', away: '{m} away',
    isThis: 'Is this the right place?', yes: 'Yes, this is it', no: 'No, go back', network: 'No internet connection. Check it and try again.', retry: 'Try again',
    howWas: 'How was your visit?', tapStar: 'Tap a star', s1: 'Poor', s2: 'Not good', s3: 'Okay', s4: 'Good', s5: 'Excellent', starOf: '{n} of 5 stars',
    details: 'What was it like?', detailsHint: 'Optional. Rate only what you want to mention.', good: 'Good', okay: 'Okay', bad: 'Bad',
    words: 'In your own words', wordsHint: 'What did you like? What should be better?', wordsPlaceholder: 'Write what really happened…',
    draft: 'Write it up for me', drafting: 'Writing from your words…', draftNote: 'AI only tidies up what you told us. Please leave out names and phone numbers.', needMore: 'Add a few words or rate one topic first.', needStar: 'Tap a star first.',
    again: 'Write it again', yourReview: 'Your review', editHint: 'Read it and change anything that is not right.', useMine: 'Use my own words instead',
    aiDown: 'The AI helper is not available right now. Your words are safe: edit them here and post them yourself.', limit: 'You have used all AI drafts for this visit. You can still edit the text.', tooMany: 'Too many requests. Please wait a minute.',
    post: 'Post it on Google', copy: 'Copy review', copied: 'Copied', open: 'Open Google Reviews',
    postHint: 'Google asks you to sign in. Paste your text, choose your stars there and press Post. Nothing is posted for you.', postEmpty: 'You can also go straight to Google and write there.',
    copyManual: 'Copying is blocked on this phone. The text is selected: press and hold it, then choose Copy.', noGoogle: 'This place has not added its Google page yet.',
    card_unknown: 'We do not recognise this card', card_unassigned: 'This card is not set up yet', card_inactive: 'This card is no longer in use',
    business_unknown: 'We could not find this place', business_unavailable: 'This place is not taking reviews here right now', oops: 'Something went wrong', findIt: 'Find the place yourself', language: 'Language', powered: 'Powered by',
  },
  mr: {
    findTitle: 'तुम्ही कुठे भेट दिली?', findText: 'आधी ठिकाण निवडा, मग तुमचा अनुभव सांगा. इथे ॲप किंवा खाते लागत नाही.',
    useLocation: 'माझ्या जवळची ठिकाणे शोधा', whyLocation: 'जवळची ठिकाणे दाखवण्यासाठी तुमचे लोकेशन एकदाच वापरले जाते. आम्ही ते साठवत नाही.',
    locating: 'तुमच्या आसपास शोधत आहोत…', or: 'किंवा नावाने शोधा', searchPlaceholder: 'नाव, शहर, परिसर किंवा कोड',
    denied: 'या पानासाठी लोकेशन बंद आहे. ठिकाण नावाने शोधा.', noGps: 'तुमचे लोकेशन मिळाले नाही. ठिकाण नावाने शोधा.',
    poor: 'तुमचे लोकेशन आत्ता अचूक नाही, म्हणून नाव नीट तपासा किंवा शोधा.', none: 'तुमच्या जवळ नोंदणीकृत ठिकाण सापडले नाही. नावाने शोधा.',
    nothing: '“{q}” साठी ठिकाण सापडले नाही. स्पेलिंग तपासा किंवा शहर टाका.', nearYou: 'तुमच्या जवळ', results: 'शोधलेली ठिकाणे', away: '{m} अंतरावर',
    isThis: 'हेच ठिकाण आहे का?', yes: 'हो, हेच आहे', no: 'नाही, मागे जा', network: 'इंटरनेट नाही. तपासून पुन्हा प्रयत्न करा.', retry: 'पुन्हा प्रयत्न करा',
    howWas: 'तुमची भेट कशी होती?', tapStar: 'स्टार निवडा', s1: 'वाईट', s2: 'फारशी चांगली नाही', s3: 'ठीक', s4: 'चांगली', s5: 'उत्तम', starOf: '5 पैकी {n} स्टार',
    details: 'काय कसे होते?', detailsHint: 'ऐच्छिक. ज्याबद्दल सांगायचे आहे तेवढेच निवडा.', good: 'चांगले', okay: 'ठीक', bad: 'वाईट',
    words: 'तुमच्या शब्दांत', wordsHint: 'काय आवडले? काय सुधारायला हवे?', wordsPlaceholder: 'जे खरे घडले ते लिहा…',
    draft: 'माझ्यासाठी नीट लिहून द्या', drafting: 'तुमच्या शब्दांतून लिहीत आहोत…', draftNote: 'AI फक्त तुम्ही सांगितलेलेच नीट मांडते. नावे आणि फोन नंबर लिहू नका.', needMore: 'आधी थोडे लिहा किंवा एखादा मुद्दा निवडा.', needStar: 'आधी स्टार निवडा.',
    again: 'पुन्हा लिहा', yourReview: 'तुमचा रिव्ह्यू', editHint: 'वाचा आणि जे बरोबर नाही ते बदला.', useMine: 'माझेच शब्द वापरा',
    aiDown: 'AI मदत आत्ता उपलब्ध नाही. तुमचे शब्द सुरक्षित आहेत: इथे बदला आणि स्वतः पोस्ट करा.', limit: 'या भेटीसाठीचे सर्व AI मसुदे वापरले. मजकूर तुम्ही बदलू शकता.', tooMany: 'खूप विनंत्या झाल्या. एक मिनिट थांबा.',
    post: 'Google वर पोस्ट करा', copy: 'रिव्ह्यू कॉपी करा', copied: 'कॉपी झाले', open: 'Google Reviews उघडा',
    postHint: 'Google साइन इन करायला सांगेल. मजकूर पेस्ट करा, तिथे स्टार निवडा आणि पोस्ट करा. तुमच्या वतीने काहीही पोस्ट होत नाही.', postEmpty: 'तुम्ही थेट Google वर जाऊनही लिहू शकता.',
    copyManual: 'या फोनवर कॉपी होत नाही. मजकूर निवडला आहे: त्यावर दाबून ठेवा आणि Copy निवडा.', noGoogle: 'या ठिकाणाने अजून Google पान जोडलेले नाही.',
    card_unknown: 'हे कार्ड ओळखता आले नाही', card_unassigned: 'हे कार्ड अजून सुरू केलेले नाही', card_inactive: 'हे कार्ड आता वापरात नाही',
    business_unknown: 'हे ठिकाण सापडले नाही', business_unavailable: 'हे ठिकाण सध्या इथे रिव्ह्यू घेत नाही', oops: 'काहीतरी चुकले', findIt: 'ठिकाण स्वतः शोधा', language: 'भाषा', powered: 'सौजन्य',
  },
  hi: {
    findTitle: 'आप कहाँ गए थे?', findText: 'पहले जगह चुनें, फिर अपना अनुभव बताएँ। यहाँ ऐप या खाता नहीं चाहिए।',
    useLocation: 'मेरे पास की जगहें खोजें', whyLocation: 'आस-पास की जगहें दिखाने के लिए आपकी लोकेशन एक बार इस्तेमाल होती है। हम इसे सेव नहीं करते।',
    locating: 'आपके आस-पास खोज रहे हैं…', or: 'या नाम से खोजें', searchPlaceholder: 'नाम, शहर, इलाका या कोड',
    denied: 'इस पेज के लिए लोकेशन बंद है। जगह को नाम से खोजें।', noGps: 'आपकी लोकेशन नहीं मिली। जगह को नाम से खोजें।',
    poor: 'आपकी लोकेशन अभी सटीक नहीं है, इसलिए नाम ध्यान से देखें या खोजें।', none: 'आपके पास कोई रजिस्टर्ड जगह नहीं मिली। नाम से खोजें।',
    nothing: '“{q}” के लिए कोई जगह नहीं मिली। स्पेलिंग देखें या शहर लिखें।', nearYou: 'आपके पास', results: 'खोज के नतीजे', away: '{m} दूर',
    isThis: 'क्या यही सही जगह है?', yes: 'हाँ, यही है', no: 'नहीं, वापस जाएँ', network: 'इंटरनेट नहीं है। जाँचकर फिर कोशिश करें।', retry: 'फिर कोशिश करें',
    howWas: 'आपका अनुभव कैसा रहा?', tapStar: 'स्टार चुनें', s1: 'खराब', s2: 'अच्छा नहीं', s3: 'ठीक-ठाक', s4: 'अच्छा', s5: 'बहुत बढ़िया', starOf: '5 में से {n} स्टार',
    details: 'क्या कैसा था?', detailsHint: 'ज़रूरी नहीं। जिसके बारे में बताना है वही चुनें।', good: 'अच्छा', okay: 'ठीक', bad: 'खराब',
    words: 'अपने शब्दों में', wordsHint: 'क्या अच्छा लगा? क्या बेहतर होना चाहिए?', wordsPlaceholder: 'जो सच में हुआ वही लिखें…',
    draft: 'मेरे लिए ठीक से लिख दें', drafting: 'आपके शब्दों से लिख रहे हैं…', draftNote: 'AI सिर्फ़ आपकी बताई बातों को ठीक से लिखता है। नाम और फ़ोन नंबर न लिखें।', needMore: 'पहले कुछ शब्द लिखें या कोई एक बात चुनें।', needStar: 'पहले स्टार चुनें।',
    again: 'फिर से लिखें', yourReview: 'आपका रिव्यू', editHint: 'पढ़ें और जो सही नहीं है उसे बदलें।', useMine: 'मेरे ही शब्द रखें',
    aiDown: 'AI मदद अभी उपलब्ध नहीं है। आपके शब्द सुरक्षित हैं: यहीं बदलें और खुद पोस्ट करें।', limit: 'इस विज़िट के सभी AI ड्राफ़्ट इस्तेमाल हो गए। आप टेक्स्ट बदल सकते हैं।', tooMany: 'बहुत ज़्यादा अनुरोध। एक मिनट रुकें।',
    post: 'Google पर पोस्ट करें', copy: 'रिव्यू कॉपी करें', copied: 'कॉपी हो गया', open: 'Google Reviews खोलें',
    postHint: 'Google साइन इन करने को कहेगा। टेक्स्ट पेस्ट करें, वहाँ स्टार चुनें और पोस्ट करें। आपकी ओर से कुछ भी पोस्ट नहीं होता।', postEmpty: 'आप सीधे Google पर जाकर भी लिख सकते हैं।',
    copyManual: 'इस फ़ोन पर कॉपी नहीं हो रहा। टेक्स्ट चुना हुआ है: उसे दबाकर रखें और Copy चुनें।', noGoogle: 'इस जगह ने अभी अपना Google पेज नहीं जोड़ा है।',
    card_unknown: 'यह कार्ड पहचाना नहीं गया', card_unassigned: 'यह कार्ड अभी चालू नहीं किया गया', card_inactive: 'यह कार्ड अब इस्तेमाल में नहीं है',
    business_unknown: 'यह जगह नहीं मिली', business_unavailable: 'यह जगह अभी यहाँ रिव्यू नहीं ले रही', oops: 'कुछ गड़बड़ हो गई', findIt: 'जगह खुद खोजें', language: 'भाषा', powered: 'संचालित:',
  },
}

const KEY = 'rv.lang'
const saved = () => { try { const v = localStorage.getItem(KEY); return S[v] ? v : null } catch { return null } }
const phone = () => { const l = (navigator.language || '').slice(0, 2); return S[l] ? l : 'en' }

const Ctx = createContext(null)
export const useLang = () => useContext(Ctx)

export function ReviewLang({ children }) {
  const [lang, set] = useState(() => saved() || phone())
  useEffect(() => { document.documentElement.lang = lang }, [lang])
  const choose = useCallback((l) => { set(l); try { localStorage.setItem(KEY, l) } catch { /* private mode */ } }, [])
  /** The business's languages: the customer's own choice wins when it is offered there. */
  const offer = useCallback((list, fallback) => set((now) => { const mine = saved(); return mine && list.includes(mine) ? mine : list.includes(fallback) ? fallback : list.includes(now) ? now : list[0] }), [])
  const value = useMemo(() => ({ lang, choose, offer, t: (k, vars) => { const s = S[lang][k] || S.en[k] || k; return vars ? s.replace(/\{(\w+)\}/g, (m, x) => vars[x] ?? m) : s } }), [lang, choose, offer])
  return <Ctx.Provider value={value}>{children}</Ctx.Provider>
}
