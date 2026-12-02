import { useEffect, useMemo, useRef, useState } from "react";
import Editor from "@monaco-editor/react";
import { apiRequest, setCsrfToken } from "./api";
import AuthPage, { type AuthUser } from "./AuthPage";
import {
  Activity, ArrowDownRight, ArrowRight, Award, BarChart3, BookOpen,
  Check, CheckCircle2, ChevronDown, ChevronRight, CircleHelp, Clock3, Code2,
  Command, Flame, Home, Lightbulb, LoaderCircle, LockKeyhole, LogOut, Menu, Play, Plus,
  RotateCcw, Send, Sparkles, Terminal, Trophy, WandSparkles, X,
} from "lucide-react";

const languages = ["JavaScript", "TypeScript", "Python", "Java", "C++", "C", "C#", "Go", "Rust", "PHP", "Ruby", "Kotlin", "Swift", "SQL", "Bash", "Dart", "R"];
const difficulties = ["Easy", "Medium", "Hard"];
const topics = [
  "Random", "Variables", "Conditions", "Loops", "Functions", "Arrays", "Strings",
  "Objects", "Recursion", "Sorting", "Searching", "Data Structures", "Algorithms", "Math and Logic",
];
const challengeTypes = ["Logic Problems", "Algorithm Problems", "Debugging", "Code Optimization"];
const navItems = [
  { id: "landing", label: "Home", icon: Home },
  { id: "dashboard", label: "Overview", icon: Activity },
  { id: "generate", label: "Challenges", icon: Code2 },
  { id: "progress", label: "Progress", icon: BarChart3 },
  { id: "history", label: "History", icon: Clock3 },
  { id: "achievements", label: "Achievements", icon: Award },
];

type TestResult = {
  number: number;
  hidden: boolean;
  passed: boolean;
  status: string;
  input: string | null;
  expectedOutput: string | null;
  actualOutput: string | null;
  error: string | null;
  runtimeSeconds: string | null;
};

type RunSummary = {
  passed: number;
  total: number;
  allPassed: boolean;
  runtimeSeconds: number;
};

type Challenge = {
  id: string;
  awardKey: string;
  title: string;
  difficulty: string;
  topic: string;
  description: string;
  instructions: string;
  inputFormat: string;
  outputFormat: string;
  constraints: string[];
  examples: { input: string; output: string; explanation: string }[];
  starterCode: string;
  starterCodeByLanguage: Record<string, string>;
  xpReward: number;
  demoFallback: boolean;
  fallbackReason?: string;
};

type ChallengeSubmissionState = {
  id: string;
  challengeId: string;
  language: string;
  code: string;
  status: "pending" | "submitted";
  allPassed?: boolean;
  xpEarned?: number;
  newCompletion?: boolean;
};

type ChallengeSession = {
  page: string;
  difficulty: string;
  language: string;
  topic: string;
  challengeType: string;
  challenge: Challenge | null;
  code: string;
  results: TestResult[];
  runSummary: RunSummary | null;
  resultTab: "tests" | "console";
  activeResult: number;
  hintCount: number;
  hintMessages: string[];
  mentorFeedback: string;
  submission: ChallengeSubmissionState | null;
};

const challengeSessionStorageKey = "codequest:challenge-session:v1";
const pages = ["landing", "dashboard", "generate", "workspace", "progress", "history", "achievements"];

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === "object" && value !== null && !Array.isArray(value);
}

function isString(value: unknown, maxLength = 50000): value is string {
  return typeof value === "string" && value.length <= maxLength;
}

function restoreChallenge(value: unknown): Challenge | null {
  if (!isRecord(value)
    || typeof value.id !== "string"
    || !/^[a-f0-9]{24}$/.test(value.id)
    || !isString(value.title, 500)
    || !isString(value.awardKey, 128)
    || !isString(value.difficulty, 30)
    || !isString(value.topic, 120)
    || !isString(value.description)
    || !isString(value.instructions)
    || !isString(value.inputFormat)
    || !isString(value.outputFormat)
    || !isString(value.starterCode)
    || typeof value.xpReward !== "number"
    || !Number.isFinite(value.xpReward)
    || value.xpReward < 0
    || typeof value.demoFallback !== "boolean") {
    return null;
  }

  const starterCodeByLanguage: Record<string, string> = {};
  if (isRecord(value.starterCodeByLanguage)) {
    for (const language of languages) {
      const starter = value.starterCodeByLanguage[language];
      if (isString(starter)) starterCodeByLanguage[language] = starter;
    }
  }
  const constraints = Array.isArray(value.constraints)
    ? value.constraints.filter((item): item is string => isString(item, 1000))
    : [];
  const examples = Array.isArray(value.examples)
    ? value.examples.filter((item): item is { input: string; output: string; explanation: string } =>
      isRecord(item)
      && isString(item.input, 10000)
      && isString(item.output, 10000)
      && isString(item.explanation, 10000))
    : [];
  const challenge: Challenge = {
    id: value.id,
    awardKey: value.awardKey,
    title: value.title,
    difficulty: value.difficulty,
    topic: value.topic,
    description: value.description,
    instructions: value.instructions,
    inputFormat: value.inputFormat,
    outputFormat: value.outputFormat,
    constraints,
    examples,
    starterCode: value.starterCode,
    starterCodeByLanguage,
    xpReward: value.xpReward,
    demoFallback: value.demoFallback,
  };
  if (isString(value.fallbackReason, 500)) challenge.fallbackReason = value.fallbackReason;
  return challenge;
}

function restoreResults(value: unknown): TestResult[] {
  if (!Array.isArray(value)) return [];
  type StoredResult = Record<string, unknown> & {
    number: number;
    hidden: boolean;
    passed: boolean;
    status: string;
  };
  return value.filter((item): item is StoredResult =>
    isRecord(item)
    && typeof item.number === "number"
    && typeof item.hidden === "boolean"
    && typeof item.passed === "boolean"
    && isString(item.status, 100)).map((item) => {
    const hidden = item.hidden;
    const nullableString = (entry: unknown, limit = 10000): string | null =>
      !hidden && isString(entry, limit) ? entry : null;
    return {
      number: item.number,
      hidden,
      passed: item.passed,
      status: item.status,
      input: nullableString(item.input),
      expectedOutput: nullableString(item.expectedOutput),
      actualOutput: nullableString(item.actualOutput),
      error: nullableString(item.error),
      runtimeSeconds: nullableString(item.runtimeSeconds, 100),
    };
  });
}

function restoreSubmission(value: unknown): ChallengeSubmissionState | null {
  if (!isRecord(value)
    || typeof value.id !== "string"
    || !/^[a-f0-9-]{36}$/i.test(value.id)
    || typeof value.challengeId !== "string"
    || !/^[a-f0-9]{24}$/i.test(value.challengeId)
    || typeof value.language !== "string"
    || !languages.includes(value.language)
    || !isString(value.code)
    || (value.status !== "pending" && value.status !== "submitted")) {
    return null;
  }
  return {
    id: value.id,
    challengeId: value.challengeId,
    language: value.language,
    code: value.code,
    status: value.status,
    ...(typeof value.allPassed === "boolean" ? { allPassed: value.allPassed } : {}),
    ...(typeof value.xpEarned === "number" ? { xpEarned: value.xpEarned } : {}),
    ...(typeof value.newCompletion === "boolean" ? { newCompletion: value.newCompletion } : {}),
  };
}

function restoreChallengeSession(): ChallengeSession {
  const defaults: ChallengeSession = {
    page: "dashboard",
    difficulty: "Easy",
    language: "JavaScript",
    topic: "Random",
    challengeType: "Logic Problems",
    challenge: null,
    code: "",
    results: [],
    runSummary: null,
    resultTab: "tests",
    activeResult: 0,
    hintCount: 0,
    hintMessages: [],
    mentorFeedback: "",
    submission: null,
  };
  try {
    const stored = sessionStorage.getItem(challengeSessionStorageKey);
    if (!stored) return defaults;
    const parsed: unknown = JSON.parse(stored);
    if (!isRecord(parsed) || parsed.version !== 1) return defaults;
    const challenge = restoreChallenge(parsed.challenge);
    const runSummary = isRecord(parsed.runSummary)
      && typeof parsed.runSummary.passed === "number"
      && typeof parsed.runSummary.total === "number"
      && Number.isFinite(parsed.runSummary.passed)
      && Number.isFinite(parsed.runSummary.total)
      && typeof parsed.runSummary.allPassed === "boolean"
      && typeof parsed.runSummary.runtimeSeconds === "number"
      && Number.isFinite(parsed.runSummary.runtimeSeconds)
      ? {
        passed: parsed.runSummary.passed,
        total: parsed.runSummary.total,
        allPassed: parsed.runSummary.allPassed,
        runtimeSeconds: parsed.runSummary.runtimeSeconds,
      }
      : null;
    const page = typeof parsed.page === "string" && pages.includes(parsed.page) ? parsed.page : defaults.page;
    const results = restoreResults(parsed.results);
    return {
      page: page === "workspace" && !challenge ? "generate" : page,
      difficulty: typeof parsed.difficulty === "string" && difficulties.includes(parsed.difficulty)
        ? parsed.difficulty
        : defaults.difficulty,
      language: typeof parsed.language === "string" && languages.includes(parsed.language)
        ? parsed.language
        : defaults.language,
      topic: typeof parsed.topic === "string" && topics.includes(parsed.topic) ? parsed.topic : defaults.topic,
      challengeType: typeof parsed.challengeType === "string" && challengeTypes.includes(parsed.challengeType)
        ? parsed.challengeType
        : defaults.challengeType,
      challenge,
      code: isString(parsed.code) ? parsed.code : "",
      results,
      runSummary,
      resultTab: parsed.resultTab === "console" ? "console" : "tests",
      activeResult: typeof parsed.activeResult === "number" && parsed.activeResult >= 0
        ? Math.min(Math.max(0, results.length - 1), Math.floor(parsed.activeResult))
        : 0,
      hintCount: typeof parsed.hintCount === "number" ? Math.min(3, Math.max(0, Math.floor(parsed.hintCount))) : 0,
      hintMessages: Array.isArray(parsed.hintMessages)
        ? parsed.hintMessages.filter((message): message is string => isString(message, 1200)).slice(0, 3)
        : [],
      mentorFeedback: isString(parsed.mentorFeedback, 6000) ? parsed.mentorFeedback : "",
      submission: restoreSubmission(parsed.submission),
    };
  } catch (error) {
    console.error("[CodeQuest] Could not restore the browser challenge session.", error);
    return defaults;
  }
}

function publicChallengeSnapshot(challenge: Challenge | null): Challenge | null {
  if (!challenge) return null;
  return {
    id: challenge.id,
    awardKey: challenge.awardKey,
    title: challenge.title,
    difficulty: challenge.difficulty,
    topic: challenge.topic,
    description: challenge.description,
    instructions: challenge.instructions,
    inputFormat: challenge.inputFormat,
    outputFormat: challenge.outputFormat,
    constraints: challenge.constraints,
    examples: challenge.examples,
    starterCode: challenge.starterCode,
    starterCodeByLanguage: Object.fromEntries(
      Object.entries(challenge.starterCodeByLanguage ?? {}).filter(([language, starter]) =>
        languages.includes(language) && typeof starter === "string"),
    ),
    xpReward: challenge.xpReward,
    demoFallback: challenge.demoFallback,
    ...(challenge.fallbackReason ? { fallbackReason: challenge.fallbackReason } : {}),
  };
}

function writeChallengeSession(session: ChallengeSession): void {
  try {
    sessionStorage.setItem(challengeSessionStorageKey, JSON.stringify({
      version: 1,
      ...session,
      challenge: publicChallengeSnapshot(session.challenge),
      results: session.results.map((result) => result.hidden
        ? { ...result, input: null, expectedOutput: null, actualOutput: null, error: null, runtimeSeconds: null }
        : result),
    }));
  } catch (error) {
    console.error("[CodeQuest] Could not save the browser challenge session.", error);
  }
}

function clearChallengeSession(): void {
  try {
    sessionStorage.removeItem(challengeSessionStorageKey);
  } catch (error) {
    console.error("[CodeQuest] Could not clear the browser challenge session.", error);
  }
}

type HistoryItem = {
  id: string;
  challengeId: string;
  title: string;
  difficulty: string;
  language: string;
  completedAt: string;
  score: number;
  passedTests: number;
  totalTests: number;
  runtimeSeconds: number;
  topic?: string;
  verdict: string;
  xpEarned: number;
  firstTry: boolean;
  code: string;
  challenge?: Challenge;
};

type ActivityDay = {
  activity_date: string;
  challenges_attempted: number;
  challenges_completed: number;
  xp_earned: number;
};

type TopicMastery = {
  topic: string;
  challenges_attempted: number;
  challenges_completed: number;
  mastery_percentage: number;
};

type Progress = {
  xp: number;
  level: number;
  streak: number;
  bestStreak: number;
  completed: number;
  attempted: number;
  history: HistoryItem[];
  lastPracticeDate: string | null;
  firstTryCompleted: string[];
  activity: ActivityDay[];
  mastery: TopicMastery[];
  user: AuthUser | null;
};

const initialProgress: Progress = {
  xp: 0,
  level: 1,
  streak: 0,
  bestStreak: 0,
  completed: 0,
  attempted: 0,
  history: [],
  lastPracticeDate: null,
  firstTryCompleted: [],
  activity: [],
  mastery: [],
  user: null,
};

const achievements = [
  { id: "first", title: "First Blood", description: "Complete your first challenge.", icon: "⚡", check: (p: Progress) => p.completed >= 1 },
  { id: "starter", title: "Logic Starter", description: "Complete 10 challenges.", icon: "🧩", check: (p: Progress) => p.completed >= 10 },
  { id: "solver", title: "Problem Solver", description: "Complete 50 challenges.", icon: "🎯", check: (p: Progress) => p.completed >= 50 },
  { id: "perfect", title: "Perfect Run", description: "Complete a challenge on your first attempt.", icon: "💎", check: (p: Progress) => p.firstTryCompleted.length > 0 },
  { id: "streak", title: "Consistency", description: "Practice for 7 days in a row.", icon: "🔥", check: (p: Progress) => p.bestStreak >= 7 },
  { id: "expert", title: "Mastermind", description: "Complete a Hard challenge.", icon: "🧠", check: (p: Progress) => p.history.some((item) => item.difficulty === "Hard" || item.difficulty === "Expert") },
];

type ProgressResponse = {
  xp: number;
  level: number;
  attempted: number;
  completed: number;
  streak: number;
  bestStreak: number;
  lastPracticeDate: string | null;
  activity: ActivityDay[];
  mastery: TopicMastery[];
  history: HistoryItem[];
  user: AuthUser;
};

function mapProgress(data: ProgressResponse): Progress {
  return {
    ...initialProgress,
    xp: data.xp,
    level: data.level,
    streak: data.streak,
    bestStreak: data.bestStreak,
    completed: data.completed,
    attempted: data.attempted,
    history: data.history,
    lastPracticeDate: data.lastPracticeDate,
    firstTryCompleted: data.history
      .filter((item) => item.verdict === "passed" && item.firstTry && item.xpEarned > 0)
      .map((item) => item.challengeId),
    activity: data.activity,
    mastery: data.mastery,
    user: data.user,
  };
}

function iconForLanguage(language: string) {
  const icons: Record<string, string> = {
    JavaScript: "JS",
    TypeScript: "TS",
    Python: "Py",
    Java: "Jv",
    "C++": "C++",
    C: "C",
    "C#": "C#",
    Go: "Go",
    Rust: "Rs",
    PHP: "PHP",
    Ruby: "Rb",
    Kotlin: "Kt",
    Swift: "Sw",
    SQL: "SQL",
    Bash: "Sh",
    Dart: "Da",
    R: "R",
  };
  return icons[language] ?? "Code";
}

function App() {
  const [challengeSession] = useState(restoreChallengeSession);
  const [resetCredentials] = useState(() => {
    const urlHash = new URLSearchParams(window.location.hash.slice(1));
    const recoveryLink = urlHash.get("type") === "recovery";
    return {
      tokenHash: new URLSearchParams(window.location.search).get("token_hash") ?? "",
      accessToken: recoveryLink ? (urlHash.get("access_token") ?? "") : "",
      refreshToken: recoveryLink ? (urlHash.get("refresh_token") ?? "") : "",
    };
  });
  const [authLoading, setAuthLoading] = useState(true);
  const [authUser, setAuthUser] = useState<AuthUser | null>(null);
  const [csrf, setCsrf] = useState("");
  const [authError, setAuthError] = useState("");
  const [page, setPage] = useState(challengeSession.page);
  const [mobileMenu, setMobileMenu] = useState(false);
  const [difficulty, setDifficulty] = useState(challengeSession.difficulty);
  const [language, setLanguage] = useState(challengeSession.language);
  const [topic, setTopic] = useState(challengeSession.topic);
  const [challengeType, setChallengeType] = useState(challengeSession.challengeType);
  const [challenge, setChallenge] = useState<Challenge | null>(challengeSession.challenge);
  const [historyReview, setHistoryReview] = useState<HistoryItem | null>(null);
  const [code, setCode] = useState(challengeSession.code);
  const [results, setResults] = useState<TestResult[]>(challengeSession.results);
  const [runSummary, setRunSummary] = useState<RunSummary | null>(challengeSession.runSummary);
  const [busy, setBusy] = useState<"generate" | "run" | "submit" | "mentor" | "hint" | null>(null);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [hintCount, setHintCount] = useState(challengeSession.hintCount);
  const [hintMessages, setHintMessages] = useState<string[]>(challengeSession.hintMessages);
  const [mentorFeedback, setMentorFeedback] = useState(challengeSession.mentorFeedback);
  const [progress, setProgress] = useState<Progress>(initialProgress);
  const [activeResult, setActiveResult] = useState(challengeSession.activeResult);
  const [resultTab, setResultTab] = useState<"tests" | "console">(challengeSession.resultTab);
  const [submission, setSubmission] = useState<ChallengeSubmissionState | null>(challengeSession.submission);
  const [showToast, setShowToast] = useState("");
  const submitting = useRef(false);
  const skipInitialCodeLoad = useRef(true);

  function persistCurrentChallengeSession(nextSubmission = submission): void {
    writeChallengeSession({
      page,
      difficulty,
      language,
      topic,
      challengeType,
      challenge,
      code,
      results,
      runSummary,
      resultTab,
      activeResult,
      hintCount,
      hintMessages,
      mentorFeedback,
      submission: nextSubmission,
    });
  }

  useEffect(() => {
    if (!authLoading && !authUser) {
      clearChallengeSession();
      return;
    }
    persistCurrentChallengeSession();
  }, [
    page, difficulty, language, topic, challengeType, challenge, code, results,
    runSummary, resultTab, activeResult, hintCount, hintMessages, mentorFeedback, submission,
    authLoading, authUser,
  ]);

  useEffect(() => {
    if (resetCredentials.tokenHash || resetCredentials.accessToken || resetCredentials.refreshToken) {
      window.history.replaceState({}, "", window.location.pathname);
    }
  }, [resetCredentials]);

  useEffect(() => {
    let active = true;
    async function restoreSession() {
      try {
        const session = await apiRequest<{ authenticated: boolean; csrfToken: string; user: AuthUser | null }>("/api/auth/me.php", {});
        if (!active) return;
        setCsrf(session.csrfToken);
        setCsrfToken(session.csrfToken);
        if (session.authenticated && session.user) {
          setAuthUser(session.user);
          const data = await apiRequest<ProgressResponse>("/api/progress.php", {});
          if (active) setProgress(mapProgress(data));
        }
      } catch (reason) {
        if (active) {
          const message = reason instanceof Error ? reason.message : "Could not restore your sign-in session.";
          setAuthError(message);
          setError(message);
        }
      } finally {
        if (active) setAuthLoading(false);
      }
    }
    void restoreSession();
    return () => { active = false; };
  }, []);

  async function reloadProgress() {
    const data = await apiRequest<ProgressResponse>("/api/progress.php", {});
    setProgress(mapProgress(data));
  }

  async function handleAuthenticated(user: AuthUser, token: string) {
    setCsrf(token);
    setCsrfToken(token);
    setAuthUser(user);
    setError("");
    setAuthError("");
    setPage("dashboard");
    try {
      await reloadProgress();
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Could not load your saved progress.");
    }
  }

  async function logout() {
    try {
      await apiRequest<{ loggedOut: boolean }>("/api/auth/logout.php", { method: "POST" });
      const session = await apiRequest<{ csrfToken: string }>("/api/auth/me.php", {});
      clearChallengeSession();
      setAuthUser(null);
      setProgress(initialProgress);
      setChallenge(null);
      setCode("");
      setResults([]);
      setRunSummary(null);
      setSubmission(null);
      setHintCount(0);
      setHintMessages([]);
      setMentorFeedback("");
      submitting.current = false;
      setCsrf(session.csrfToken);
      setCsrfToken(session.csrfToken);
      setPage("dashboard");
      setShowToast("");
      setError("");
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Could not log out.");
    }
  }

  useEffect(() => {
    if (!challenge) return;
    if (skipInitialCodeLoad.current) {
      skipInitialCodeLoad.current = false;
      if (challenge.id === challengeSession.challenge?.id && language === challengeSession.language) return;
    }
    const key = `codequest:code:${challenge.id}:${language}`;
    const saved = localStorage.getItem(key);
    setCode(saved ?? challenge.starterCodeByLanguage?.[language] ?? challenge.starterCode ?? "");
  }, [challenge, language]);

  useEffect(() => {
    if (challenge) localStorage.setItem(`codequest:code:${challenge.id}:${language}`, code);
  }, [challenge, code, language]);

  useEffect(() => {
    if (!showToast) return;
    const timer = window.setTimeout(() => setShowToast(""), 3200);
    return () => window.clearTimeout(timer);
  }, [showToast]);

  const completedCount = progress.completed;
  const successRate = progress.attempted ? Math.round((completedCount / progress.attempted) * 100) : 0;
  const level = progress.level;
  const xpInLevel = progress.xp % 500;
  const nextLevelXp = 500 - xpInLevel;
  const unlocked = useMemo(() => new Set(achievements.filter((item) => item.check(progress)).map((item) => item.id)), [progress]);

  async function generateChallenge() {
    setBusy("generate");
    setError("");
    setNotice("");
    try {
      const { challenge: generated } = await apiRequest<{ challenge: Challenge }>("/api/generate.php", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ difficulty, language, topic, type: challengeType }),
      });
      setChallenge(generated);
      setCode(generated.starterCodeByLanguage?.[language] ?? generated.starterCode ?? "");
      setResults([]);
      setRunSummary(null);
      setSubmission(null);
      setHintCount(0);
      setHintMessages([]);
      setMentorFeedback("");
      setPage("workspace");
      setNotice(generated.demoFallback
        ? generated.fallbackReason
          ? `Gemini could not generate a challenge: ${generated.fallbackReason} Using a built-in exercise instead.`
          : "Demo mode: using a built-in Easy exercise. Add a Gemini key to generate custom challenges."
        : "AI challenge generated. Hidden test cases remain server-side.");
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Could not generate a challenge.");
    } finally {
      setBusy(null);
    }
  }

  async function execute(submit: boolean) {
    if (!challenge) return;
    if (submit && submitting.current) return;
    const alreadySubmitted = submission?.status === "submitted"
      && submission.challengeId === challenge.id
      && submission.language === language
      && submission.code === code;
    if (submit && alreadySubmitted) {
      setNotice("This exact solution has already been submitted. Change your code before submitting again.");
      return;
    }

    let submissionId: string | undefined;
    if (submit) {
      const reusablePendingSubmission = submission?.status === "pending"
        && submission.challengeId === challenge.id
        && submission.language === language
        && submission.code === code;
      submissionId = reusablePendingSubmission ? submission.id : crypto.randomUUID();
      const pendingSubmission: ChallengeSubmissionState = {
        id: submissionId,
        challengeId: challenge.id,
        language,
        code,
        status: "pending",
      };
      setSubmission(pendingSubmission);
      persistCurrentChallengeSession(pendingSubmission);
      submitting.current = true;
    }

    setBusy(submit ? "submit" : "run");
    setError("");
    setNotice("");
    try {
      const data = await apiRequest<{
        results: TestResult[];
        passed: number;
        total: number;
        allPassed: boolean;
        runtimeSeconds: number;
        xpEarned?: number;
        newCompletion?: boolean;
        currentLevel?: number;
      }>("/api/run.php", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({
          challengeId: challenge.id,
          code,
          language,
          submit,
          ...(submissionId ? { submissionId } : {}),
        }),
      });
      setResults(data.results);
      setRunSummary({ passed: data.passed, total: data.total, allPassed: data.allPassed, runtimeSeconds: data.runtimeSeconds });
      setMentorFeedback("");
      setActiveResult(0);
      setResultTab("tests");
      if (submit) {
        if (!submissionId) throw new Error("The submission could not be identified. Try again.");
        setSubmission({
          id: submissionId,
          challengeId: challenge.id,
          language,
          code,
          status: "submitted",
          allPassed: data.allPassed,
          xpEarned: data.xpEarned ?? 0,
          newCompletion: data.newCompletion ?? false,
        });
        await reloadProgress();
        if (!data.allPassed) {
          setNotice("Not quite there yet. Review the failing public case and try a hint.");
        } else if (!data.newCompletion) {
          setNotice("All tests passed. XP was already awarded for this challenge.");
        } else {
          setShowToast(`Challenge complete · +${data.xpEarned ?? 0} XP`);
        }
      }
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Could not run code.");
    } finally {
      if (submit) submitting.current = false;
      setBusy(null);
    }
  }

  async function askMentor() {
    if (!challenge || !runSummary) return;
    setBusy("mentor");
    setError("");
    try {
      const data = await apiRequest<{ feedback: string }>("/api/mentor.php", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ action: "feedback", challengeId: challenge.id, code }),
      });
      setMentorFeedback(data.feedback);
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Could not get mentor feedback.");
    } finally {
      setBusy(null);
    }
  }

  async function chooseHint() {
    if (!challenge || busy !== null || hintCount >= 3) return;
    const level = hintCount + 1;
    setBusy("hint");
    setError("");
    try {
      const data = await apiRequest<{ hint: string; source: "ai" | "fallback" | "saved"; notice?: string }>("/api/mentor.php", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ action: "hint", challengeId: challenge.id, code, level }),
      });
      setHintMessages((current) => [...current, data.hint]);
      setHintCount(level);
      if (data.notice) setNotice(data.notice);
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Could not get a hint.");
    } finally {
      setBusy(null);
    }
  }

  function resetEditor() {
    if (!challenge) return;
    const starter = challenge.starterCodeByLanguage?.[language] ?? challenge.starterCode ?? "";
    setCode(starter);
    setResults([]);
    setRunSummary(null);
    setShowToast("Editor reset to starter code");
  }

  function changePage(next: string) {
    setPage(next);
    setMobileMenu(false);
    setError("");
  }

  function navigateToTab(next: string) {
    if (next === "generate" && challenge) setHistoryReview(null);
    changePage(next === "generate" && challenge ? "workspace" : next);
  }

  function startNewChallenge() {
    setHistoryReview(null);
    changePage("generate");
  }

  function continuePractice() {
    setHistoryReview(null);
    changePage(challenge ? "workspace" : "generate");
  }

  const activeNavigationPage = page === "workspace" ? "generate" : page;
  const pageTitle = navItems.find((item) => item.id === activeNavigationPage)?.label ?? "Practice";
  const visibleResult = results[activeResult];
  const alreadySubmittedCurrentCode = Boolean(
    challenge
    && submission?.status === "submitted"
    && submission.challengeId === challenge.id
    && submission.language === language
    && submission.code === code,
  );
  const retryingPendingSubmission = Boolean(
    challenge
    && submission?.status === "pending"
    && submission.challengeId === challenge.id
    && submission.language === language
    && submission.code === code,
  );

  if (authLoading) {
    return <main className="auth-page"><div className="auth-loading"><LoaderCircle className="spin" size={22} /> Restoring your session...</div></main>;
  }
  if (!authUser) {
    return <AuthPage
      csrfToken={csrf}
      resetTokenHash={resetCredentials.tokenHash}
      resetAccessToken={resetCredentials.accessToken}
      resetRefreshToken={resetCredentials.refreshToken}
      initialError={authError}
      onCsrfToken={(token) => { setCsrf(token); setCsrfToken(token); }}
      onAuthenticated={handleAuthenticated}
    />;
  }

  return (
    <div className="app-shell">
      <aside className={`sidebar ${mobileMenu ? "sidebar-open" : ""}`}>
        <div className="brand-lockup">
          <button className="brand-home" onClick={() => changePage("landing")} aria-label="CodeQuest AI home">
            <div className="brand-mark"><Code2 size={19} strokeWidth={2.2} /></div>
            <span className="brand-home-copy"><span className="brand-name">codequest<span>ai</span></span><small>DEVELOPER TRAINING</small></span>
          </button>
          <button className="icon-btn mobile-close" onClick={() => setMobileMenu(false)} aria-label="Close menu"><X size={18} /></button>
        </div>
        <div className="workspace-label">WORKSPACE</div>
        <nav className="side-nav" aria-label="Main navigation">
          {navItems.map(({ id, label, icon: Icon }) => (
            <button key={id} className={`nav-link ${activeNavigationPage === id ? "active" : ""}`} onClick={() => navigateToTab(id)}>
              <Icon size={17} strokeWidth={1.8} /><span>{label}</span>
              {id === "achievements" && unlocked.size > 0 && <span className="nav-count">{unlocked.size}</span>}
            </button>
          ))}
        </nav>
        <div className="sidebar-bottom">
          <div className="level-card">
            <div className="level-top"><span className="level-icon"><Sparkles size={14} /></span><span>LEVEL {level}</span><b>{xpInLevel}<small>/500 XP</small></b></div>
            <div className="progress-track"><span style={{ width: `${(xpInLevel / 500) * 100}%` }} /></div>
            <p>{nextLevelXp} XP to level {level + 1}</p>
          </div>
          <button className="profile-button" onClick={() => void logout()} aria-label="Sign out">
            <div className="avatar">{(authUser.fullName || authUser.username).slice(0, 1).toUpperCase()}</div><div className="profile-copy"><strong>{authUser.fullName}</strong><span>@{authUser.username} · Sign out</span></div><LogOut size={14} />
          </button>
        </div>
      </aside>

      {mobileMenu && <button className="sidebar-overlay" aria-label="Close menu" onClick={() => setMobileMenu(false)} />}
      <main className="main-area">
        <header className="topbar">
          <button className="icon-btn mobile-menu" onClick={() => setMobileMenu(true)} aria-label="Open menu"><Menu size={19} /></button>
          <div className="breadcrumb"><span>CodeQuest</span><ChevronRight size={14} /><strong>{pageTitle}</strong></div>
          <div className="topbar-right">
            <div className="top-streak"><Flame size={15} /><strong>{progress.streak}</strong><span>day streak</span></div>
            <div className="top-xp"><Sparkles size={14} /><strong>{progress.xp.toLocaleString()}</strong><span>XP</span></div>
            <div className="top-avatar" title={authUser.email}>{(authUser.fullName || authUser.username).slice(0, 1).toUpperCase()}</div>
          </div>
        </header>

        <div className={`page-content ${page === "workspace" ? "workspace-page" : ""}`}>
          {error && <div className="alert alert-error"><CircleHelp size={17} /><span>{error}</span><button onClick={() => setError("")} aria-label="Dismiss error"><X size={15} /></button></div>}
          {notice && <div className="alert alert-note"><Sparkles size={16} /><span>{notice}</span><button onClick={() => setNotice("")} aria-label="Dismiss notice"><X size={15} /></button></div>}

          {page === "landing" && <LandingPage onStart={startNewChallenge} onExplore={() => changePage("dashboard")} />}

          {page === "dashboard" && (
            <Dashboard
              progress={progress}
              level={level}
              successRate={successRate}
              onStart={startNewChallenge}
              onContinue={continuePractice}
              latest={progress.history[0]}
            />
          )}

          {page === "generate" && (
            <section className="content-column">
              <PageHeading eyebrow="PRACTICE ARENA" title="Choose your next challenge" sub="Tune a short practice session to what you want to improve." />
              <div className="generator-layout">
                <div className="panel generator-panel">
                  <div className="panel-heading"><div className="panel-icon purple"><WandSparkles size={17} /></div><div><h2>Challenge setup</h2><p>Customize your next exercise</p></div><span className="optional-chip">AI ASSISTED</span></div>
                  <div className="form-grid">
                    <SelectField label="Difficulty" value={difficulty} options={difficulties} onChange={setDifficulty} />
                    <SelectField label="Programming language" value={language} options={languages} onChange={setLanguage} />
                    <SelectField label="Topic" value={topic} options={topics} onChange={setTopic} />
                    <SelectField label="Challenge type" value={challengeType} options={challengeTypes} onChange={setChallengeType} />
                  </div>
                  <div className="generator-footer">
                    <span><LockKeyhole size={13} /> Hidden tests stay server-side</span>
                    <button className="button button-primary" onClick={generateChallenge} disabled={busy !== null}>
                      {busy === "generate" ? <LoaderCircle className="spin" size={16} /> : <Sparkles size={16} />}
                      {busy === "generate" ? "Preparing..." : "Generate challenge"}
                      {busy !== "generate" && <ArrowRight size={15} />}
                    </button>
                  </div>
                </div>
                <div className="generator-aside">
                  <div className="panel mini-tip"><div className="tip-heading"><Lightbulb size={17} /><span>SMART PRACTICE</span></div><h3>Small steps, real progress.</h3><p>Try solving without hints first. If you get stuck, ask your mentor for a nudge — hints unlock one at a time.</p><div className="tip-line"><CheckCircle2 size={15} /> Public and hidden test cases</div><div className="tip-line"><CheckCircle2 size={15} /> Progress saved to your account</div></div>
                  <div className="session-card"><div className="session-card-icon"><Flame size={17} /></div><div><b>{progress.streak} day streak</b><span>Keep your momentum going.</span></div></div>
                </div>
              </div>
              <div className="section-title-row"><div><h2>Recent submissions</h2><p>Your five most recent attempts.</p></div><button className="text-button" onClick={() => changePage("history")}>View history <ArrowRight size={14} /></button></div>
              <RecentList history={progress.history.slice(0, 3)} onSelect={(item) => {
                setHistoryReview(item);
                changePage("workspace");
              }} />
            </section>
          )}

          {page === "workspace" && (
            historyReview ? (
              <section className="content-column">
                <PageHeading eyebrow="SUBMISSION REVIEW" title={historyReview.title} sub={`${historyReview.language} · ${historyReview.verdict} · ${historyReview.completedAt}`} />
                <div className="panel problem-panel"><pre className="submission-code-review">{historyReview.code}</pre></div>
                <button className="button button-quiet" onClick={() => { setHistoryReview(null); changePage(challenge ? "workspace" : "generate"); }}>
                  Return to active challenge
                </button>
              </section>
            ) : challenge ? (
              <section className="workspace">
                <div className="workspace-head">
                  <div className="workspace-title-group"><button className="back-link" onClick={startNewChallenge}><ArrowDownRight size={14} /> Challenges</button><h1>{challenge.title}</h1><div className="challenge-meta"><DifficultyBadge difficulty={challenge.difficulty} /><span className="meta-dot" />{challenge.topic}<span className="meta-dot" /><span><Sparkles size={13} /> {challenge.xpReward} XP</span></div></div>
                  <button className="button button-quiet" onClick={startNewChallenge}><Plus size={15} /> New challenge</button>
                </div>
                <div className="ide-grid">
                  <div className="problem-column">
                    <div className="panel problem-panel">
                      <div className="problem-tabs"><span className="problem-tab active"><BookOpen size={14} /> Description</span><span className="problem-tab-side">01 / 01</span></div>
                      <div className="problem-content">
                        <p>{challenge.description}</p>
                        <p>{challenge.instructions}</p>
                        <h3>Input format</h3><p className="secondary-copy">{challenge.inputFormat}</p>
                        <h3>Output format</h3><p className="secondary-copy">{challenge.outputFormat}</p>
                        {challenge.constraints?.length > 0 && <><h3>Constraints</h3><ul className="constraint-list">{challenge.constraints.map((item, index) => <li key={index}><code>{item}</code></li>)}</ul></>}
                        {challenge.examples?.map((example, index) => <div key={index}><h3>Example {index + 1}</h3><div className="example-box"><div><span>INPUT</span><pre>{example.input}</pre></div><div><span>OUTPUT</span><pre>{example.output}</pre></div></div><p className="example-explanation">{example.explanation}</p></div>)}
                      </div>
                      <div className="mentor-box">
                        <div className="mentor-top"><span className="mentor-avatar"><Sparkles size={14} /></span><div><b>AI Mentor</b><span>Hints first. Solutions only if you ask.</span></div><span className="online-dot" /></div>
                        {hintMessages.length > 0 && <div className="hint-list">{hintMessages.map((hint, index) => <div className="hint-card" key={index}><span>HINT {index + 1}</span><p>{hint}</p></div>)}</div>}
                        <button className="hint-button" onClick={chooseHint} disabled={busy !== null || hintCount >= 3}>{busy === "hint" ? <LoaderCircle className="spin" size={14} /> : <Lightbulb size={14} />}{busy === "hint" ? "Thinking..." : hintCount >= 3 ? "No more hints" : hintCount === 0 ? "Get a hint" : "Get next hint"}<span>{hintCount}/3</span></button>
                        {runSummary && <button className="mentor-ask-button" onClick={askMentor} disabled={busy !== null}>{busy === "mentor" ? <LoaderCircle className="spin" size={13} /> : <Sparkles size={13} />}{busy === "mentor" ? "Thinking..." : "Ask AI to explain results"}</button>}
                        {mentorFeedback && <div className="mentor-feedback">{mentorFeedback}</div>}
                      </div>
                    </div>
                  </div>
                  <div className="editor-column">
                    <div className="panel editor-panel">
                      <div className="editor-toolbar"><div className="editor-language"><span className="language-icon">{iconForLanguage(language)}</span><select aria-label="Programming language" value={language} onChange={(event) => { setLanguage(event.target.value); setResults([]); setRunSummary(null); }} >{languages.map((item) => <option key={item}>{item}</option>)}</select><ChevronDown size={13} /></div><div className="editor-actions"><button title="Reset starter code" onClick={resetEditor}><RotateCcw size={14} /></button><span className="editor-separator" /><span className="saved-indicator"><span /> Saved locally</span></div></div>
                      <div className="editor-wrap"><Editor height="100%" language={monacoLanguage(language)} theme="vs-dark" value={code} onChange={(value) => setCode(value ?? "")} options={{ fontSize: 13, minimap: { enabled: false }, scrollBeyondLastLine: false, automaticLayout: true, padding: { top: 16, bottom: 14 }, lineNumbersMinChars: 3, renderLineHighlight: "line", cursorBlinking: "smooth", smoothScrolling: true, tabSize: 2, wordWrap: "on" }} /></div>
                      <div className="editor-footer"><div className="keyboard-hint"><Command size={12} /> <span>Autosaved to this browser</span></div><div className="editor-buttons"><button className="button button-quiet" onClick={() => execute(false)} disabled={busy !== null}><Play size={14} />{busy === "run" ? "Running..." : "Run code"}</button><button className="button button-primary" onClick={() => execute(true)} disabled={busy !== null || alreadySubmittedCurrentCode}><Send size={14} />{busy === "submit" ? "Submitting..." : alreadySubmittedCurrentCode ? "Already submitted" : retryingPendingSubmission ? "Retry submit" : "Submit solution"}</button></div></div>
                    </div>
                    <div className="panel results-panel">
                      <div className="results-top"><div className="result-tabs"><button className={resultTab === "tests" ? "selected" : ""} onClick={() => setResultTab("tests")}><CheckCircle2 size={14} /> Test results {runSummary && <span className="tab-count">{runSummary.passed}/{runSummary.total}</span>}</button><button className={resultTab === "console" ? "selected" : ""} onClick={() => setResultTab("console")}><Terminal size={14} /> Console</button></div><span className="runtime">{runSummary ? `${runSummary.runtimeSeconds}s visible test time` : "Ready to run"}</span></div>
                      {!runSummary ? <div className="results-empty"><div className="empty-terminal"><Terminal size={18} /></div><b>Your results will appear here</b><span>Run your code to check it against public and hidden test cases.</span></div> : resultTab === "tests" ? (
                        <div className="results-content"><div className="result-summary"><div className={`result-state ${runSummary.allPassed ? "success" : "failure"}`}>{runSummary.allPassed ? <CheckCircle2 size={16} /> : <X size={16} />}{runSummary.allPassed ? "All tests passed" : "Some tests failed"}</div><span>{runSummary.passed} / {runSummary.total} passed</span></div><div className="test-list">{results.map((result, index) => <button key={result.number} className={`test-row ${activeResult === index ? "is-active" : ""}`} onClick={() => setActiveResult(index)}><span className={`test-status ${result.passed ? "passed" : "failed"}`}>{result.passed ? <Check size={12} /> : <X size={12} />}</span><span>{result.hidden ? `Hidden test ${result.number}` : `Test case ${result.number}`}</span><span className={`test-description ${result.passed ? "" : "bad"}`}>{result.status === "Accepted" ? (result.passed ? "Passed" : "Output mismatch") : result.status}</span><ChevronRight size={13} /></button>)}</div>{visibleResult && !visibleResult.hidden && <div className="test-detail"><div><span>INPUT</span><pre>{visibleResult.input || "(empty)"}</pre></div><div className="output-pair"><div><span>EXPECTED</span><pre>{visibleResult.expectedOutput || "(empty)"}</pre></div><div><span>ACTUAL</span><pre className={!visibleResult.passed ? "bad-output" : ""}>{visibleResult.error || visibleResult.actualOutput || "(empty)"}</pre></div></div></div>}{results.some((result) => result.hidden && !result.passed) && <div className="hidden-test-note"><LockKeyhole size={13} /> At least one hidden test failed. Its input and expected output are kept private.</div>}</div>
                      ) : <div className="console-content">{results.filter((result) => result.error).length ? results.filter((result) => result.error).map((result) => <pre key={result.number}>{result.error}</pre>) : <span>No runtime or compilation errors.</span>}</div>}
                    </div>
                  </div>
                </div>
              </section>
            ) : <section className="content-column"><PageHeading eyebrow="WORKSPACE" title="No active challenge" sub="Generate a challenge to start a practice session." /><button className="button button-primary" onClick={startNewChallenge}>Generate a challenge <ArrowRight size={15} /></button></section>
          )}

          {page === "progress" && <ProgressPage progress={progress} level={level} successRate={successRate} />}
          {page === "history" && <HistoryPage history={progress.history} onPractice={startNewChallenge} onOpen={(item) => {
            setHistoryReview(item);
            changePage("workspace");
          }} />}
          {page === "achievements" && <AchievementsPage unlocked={unlocked} />}
        </div>
      </main>
      {showToast && <div className="toast"><CheckCircle2 size={16} />{showToast}<button onClick={() => setShowToast("")} aria-label="Dismiss"><X size={14} /></button></div>}
    </div>
  );
}

function monacoLanguage(language: string) {
  const mappings: Record<string, string> = {
    JavaScript: "javascript",
    TypeScript: "typescript",
    Python: "python",
    Java: "java",
    "C++": "cpp",
    C: "c",
    "C#": "csharp",
    Go: "go",
    Rust: "rust",
    PHP: "php",
    Ruby: "ruby",
    Kotlin: "kotlin",
    Swift: "swift",
    SQL: "sql",
    Bash: "shell",
    Dart: "dart",
    R: "r",
  };
  return mappings[language] ?? "javascript";
}

function PageHeading({ eyebrow, title, sub }: { eyebrow: string; title: string; sub: string }) {
  return <div className="page-heading"><span className="eyebrow">{eyebrow}</span><h1>{title}</h1><p>{sub}</p></div>;
}

function SelectField({ label, value, options, onChange }: { label: string; value: string; options: string[]; onChange: (value: string) => void }) {
  return <label className="select-field"><span>{label}</span><div className="select-wrap"><select value={value} onChange={(event) => onChange(event.target.value)}>{options.map((item) => <option key={item}>{item}</option>)}</select><ChevronDown size={15} /></div></label>;
}

function DifficultyBadge({ difficulty }: { difficulty: string }) {
  return <span className={`difficulty-badge ${difficulty.toLowerCase()}`}><i />{difficulty}</span>;
}

function Dashboard({ progress, level, successRate, onStart, onContinue, latest }: { progress: Progress; level: number; successRate: number; onStart: () => void; onContinue: () => void; latest?: HistoryItem }) {
  const stats = [
    { title: "Total XP", value: progress.xp.toLocaleString(), detail: `Level ${level}`, icon: Sparkles, tone: "purple", trend: "+XP" },
    { title: "Challenges attempted", value: String(progress.attempted), detail: "All submitted solutions", icon: Code2, tone: "blue", trend: "Attempts" },
    { title: "Challenges completed", value: String(progress.completed), detail: "Unique completed challenges", icon: CheckCircle2, tone: "green", trend: "Completed" },
    { title: "Success rate", value: `${successRate}%`, detail: `${progress.attempted} submissions`, icon: BarChart3, tone: "blue", trend: "Overall" },
    { title: "Longest streak", value: `${progress.bestStreak} days`, detail: `Current: ${progress.streak} days`, icon: Flame, tone: "orange", trend: "Best" },
  ];
  return <section className="content-column dashboard">
    <div className="welcome-row"><div><span className="eyebrow">{new Date().toLocaleDateString("en-US", { weekday: "long" }).toUpperCase()}, YOUR PRACTICE SPACE</span><h1>Good to see you, {progress.user?.fullName ?? "coder"} <span className="wave">✦</span></h1><p>One focused challenge is all it takes to move forward.</p></div><button className="button button-primary" onClick={onContinue}><Play size={14} fill="currentColor" /> Continue practice</button></div>
    <div className="stats-grid">{stats.map(({ title, value, detail, icon: Icon, tone, trend }) => <div className="panel stat-card" key={title}><div className={`stat-icon ${tone}`}><Icon size={17} /></div><div className="stat-trend">{trend}</div><span className="stat-label">{title}</span><strong>{value}</strong><small>{detail}</small></div>)}</div>
    <div className="dashboard-main-grid">
      <div className="panel activity-panel"><div className="panel-heading compact"><div><h2>Practice activity</h2><p>Your coding rhythm over the last 7 days</p></div><span className="activity-period">LAST 7 DAYS <ChevronDown size={12} /></span></div><ActivityChart activity={progress.activity} /></div>
      <div className="panel recommended-panel"><div className="recommended-top"><div className="recommend-icon"><WandSparkles size={17} /></div><span>RECOMMENDED NEXT</span><span className="recommend-dot" /></div><h2>{progress.completed ? "Keep your momentum." : "Start with a quick win."}</h2><p>{progress.completed ? "Build on your recent practice with another focused exercise." : "Warm up with an easy problem and get comfortable in the editor."}</p><div className="recommend-meta"><DifficultyBadge difficulty="Easy" /><span>Private edge cases</span><span>~10 min</span></div><button className="button button-primary full-button" onClick={onStart}>Start a challenge <ArrowRight size={15} /></button></div>
    </div>
    <div className="dashboard-bottom-grid"><div><div className="section-title-row"><div><h2>Recent activity</h2><p>Your latest submissions</p></div></div><RecentList history={progress.history.slice(0, 3)} /></div><div className="panel daily-card"><div className="daily-icon"><Sparkles size={16} /></div><span className="eyebrow">DAILY QUEST</span><h3>{latest ? "Your next win is waiting." : "Make today count."}</h3><p>Complete one challenge today to start building a consistent learning habit.</p><button className="text-button" onClick={onStart}>Take today's challenge <ArrowRight size={14} /></button></div></div>
  </section>;
}

function LandingPage({ onStart, onExplore }: { onStart: () => void; onExplore: () => void }) {
  const features = [
    { icon: Code2, title: "Real coding practice", text: "Write and run solutions in a focused workspace with a familiar editor." },
    { icon: Lightbulb, title: "Hints that teach", text: "Get progressive clues that guide your thinking without giving away answers." },
    { icon: LockKeyhole, title: "Meaningful test results", text: "Check public examples and private edge cases in an isolated sandbox." },
    { icon: BarChart3, title: "Progress you can see", text: "Build a steady habit with XP, streaks, history, and milestones." },
  ];
  return <section className="landing-page">
    <div className="landing-hero">
      <div className="landing-copy"><span className="eyebrow"><span className="hero-dot" /> YOUR NEXT LEVEL STARTS HERE</span><h1>Train Your Logic.<br /><span>Master Your Code.</span></h1><p>Build sharper problem-solving skills, one well-crafted coding challenge at a time. Practice at your pace, learn from every attempt, and make progress that sticks.</p><div className="landing-actions"><button className="button button-primary" onClick={onStart}>Start coding <ArrowRight size={15} /></button><button className="button button-quiet" onClick={onExplore}>Explore dashboard</button></div><div className="landing-proof"><span><CheckCircle2 size={14} /> 17 programming languages</span><span><LockKeyhole size={13} /> Private test cases</span></div></div>
      <div className="hero-visual"><div className="hero-glow" /><div className="hero-window"><div className="hero-window-bar"><span /><span /><span /><b>challenge.js</b><span className="hero-window-status">EXAMPLE</span></div><div className="hero-code"><div><i>01</i><span><b>function</b> <strong>solve</strong>(values) {"{"}</span></div><div><i>02</i><span>  <b>const</b> [a, b] = values;</span></div><div><i>03</i><span>  <b>return</b> a + b;</span></div><div><i>04</i><span>{"}"}</span></div><div className="hero-code-gap" /><div><i>05</i><span className="code-success"><Terminal size={13} /> Example output: 5</span></div></div><div className="hero-xp"><span>Example input: 2, 3</span><b>Output: 5</b></div></div><div className="hero-float-card"><span className="float-icon"><Flame size={15} /></span><div><b>Keep your streak</b><span>One challenge a day</span></div></div></div>
    </div>
    <div className="landing-metrics"><div><b>17</b><span>supported languages</span></div><i /><div><b>3</b><span>difficulty levels</span></div><i /><div><b>1</b><span>focused challenge at a time</span></div></div>
    <div className="landing-section"><div className="landing-section-heading"><span className="eyebrow">BUILT FOR HOW YOU LEARN</span><h2>Practice that feels like progress.</h2><p>Everything you need to go from “I’m stuck” to “I’ve got this.”</p></div><div className="landing-feature-grid">{features.map(({ icon: Icon, title, text }) => <div className="panel landing-feature" key={title}><div className="landing-feature-icon"><Icon size={17} /></div><h3>{title}</h3><p>{text}</p></div>)}</div></div>
    <div className="landing-section landing-difficulty"><div className="landing-section-heading"><span className="eyebrow">YOUR PACE, YOUR PATH</span><h2>Start where you are.</h2><p>Choose a level that challenges you without getting in your way.</p></div><div className="difficulty-preview-grid"><div className="difficulty-preview beginner"><span>01 / BEGINNER</span><h3>Build your foundations</h3><p>Get comfortable with core concepts and develop a reliable problem-solving rhythm.</p></div><div className="difficulty-preview intermediate"><span>02 / INTERMEDIATE</span><h3>Stretch your thinking</h3><p>Connect ideas, explore new patterns, and learn to handle tricky edge cases.</p></div><div className="difficulty-preview expert"><span>03 / EXPERT</span><h3>Take on the hard ones</h3><p>Work through deeper algorithmic challenges and refine your approach.</p></div></div></div>
    <div className="landing-how"><div className="landing-section-heading"><span className="eyebrow">A SIMPLE LOOP</span><h2>Learn by doing.</h2></div><div className="how-grid"><div><span>01</span><b>Pick a challenge</b><p>Choose your focus, language, and level.</p></div><div><span>02</span><b>Think it through</b><p>Write a solution and use hints when you need them.</p></div><div><span>03</span><b>Run, learn, repeat</b><p>Get real results, track your growth, and keep going.</p></div></div></div>
    <div className="landing-cta"><div><span className="eyebrow">READY WHEN YOU ARE</span><h2>Your next breakthrough starts with one problem.</h2><p>Jump into a challenge and put your skills to work.</p></div><button className="button button-primary" onClick={onStart}>Start your first challenge <ArrowRight size={15} /></button></div>
    <footer className="landing-footer"><span>© CodeQuest AI</span><span>Practice with purpose.</span><button onClick={onExplore}>Open your dashboard <ArrowRight size={13} /></button></footer>
  </section>;
}

function ActivityChart({ activity }: { activity: ActivityDay[] }) {
  const values = Array.from({ length: 7 }, (_, index) => {
    const date = new Date();
    date.setUTCDate(date.getUTCDate() - (6 - index));
    const key = date.toISOString().slice(0, 10);
    const record = activity.find((item) => item.activity_date === key);
    return {
      count: record?.challenges_attempted ?? 0,
      day: date.toLocaleDateString("en-US", { weekday: "short", timeZone: "UTC" }).slice(0, 1),
    };
  });
  const max = Math.max(2, ...values.map((value) => value.count));
  return <div className="activity-chart"><div className="chart-y-labels"><span>{max}</span><span>{Math.ceil(max / 2)}</span><span>0</span></div><div className="chart-bars">{values.map((value, index) => <div className="chart-column" key={index}><div className="bar-track"><span style={{ height: `${Math.max(value.count ? 18 : 6, (value.count / max) * 100)}%` }} className={value.count ? "has-value" : ""} /></div><span className="chart-day">{value.day}</span></div>)}</div></div>;
}

function RecentList({ history, onSelect }: { history: HistoryItem[]; onSelect?: (item: HistoryItem) => void }) {
  if (history.length === 0) return <div className="empty-state compact-empty"><div className="empty-icon"><Code2 size={18} /></div><span>No submissions yet. Your next practice session starts here.</span></div>;
  return <div className="recent-list">{history.map((item) => <button className="recent-row" key={item.id} onClick={() => onSelect?.(item)}><div className={`recent-status ${item.verdict === "passed" ? "" : "failed"}`}>{item.verdict === "passed" ? <Check size={14} /> : <X size={14} />}</div><div className="recent-copy"><b>{item.title}</b><span>{item.language} <i /> {new Date(item.completedAt).toLocaleDateString()}</span></div><DifficultyBadge difficulty={item.difficulty} /><span className={`recent-score ${item.verdict !== "passed" ? "failed" : ""}`}>{item.score}%</span></button>)}</div>;
}

function ProgressPage({ progress, level, successRate }: { progress: Progress; level: number; successRate: number }) {
  return <section className="content-column"><PageHeading eyebrow="YOUR DEVELOPMENT" title="Progress overview" sub="A clear look at your practice habits and what you've accomplished." /><div className="stats-grid progress-stats"><StatSimple icon={<Code2 size={16} />} label="Challenges attempted" value={String(progress.attempted)} tone="blue" /><StatSimple icon={<CheckCircle2 size={16} />} label="Challenges completed" value={String(progress.completed)} tone="green" /><StatSimple icon={<BarChart3 size={16} />} label="Success rate" value={`${successRate}%`} tone="purple" /><StatSimple icon={<Flame size={16} />} label="Longest streak" value={`${progress.bestStreak} days`} tone="orange" /></div><div className="progress-grid"><div className="panel activity-panel"><div className="panel-heading compact"><div><h2>Coding activity</h2><p>Attempts over the last seven days</p></div></div><ActivityChart activity={progress.activity} /></div><div className="panel level-progress"><div className="panel-heading compact"><div><h2>Level progression</h2><p>Your experience points</p></div></div><div className="level-progress-main"><span className="level-number">{level}</span><div><b>Level {level} explorer</b><span>{progress.xp} total XP</span></div></div><div className="progress-track large"><span style={{ width: `${(progress.xp % 500) / 5}%` }} /></div><div className="level-progress-foot"><span>Level {level}</span><span>{500 - (progress.xp % 500)} XP to level {level + 1}</span></div></div><div className="panel mastery-panel"><div className="panel-heading compact"><div><h2>Topic mastery</h2><p>Based on your saved challenge results</p></div></div>{progress.mastery.length ? progress.mastery.map((item) => <div className="mastery-row" key={item.topic}><span>{item.topic}</span><div className="mastery-track"><span style={{ width: `${item.mastery_percentage}%` }} /></div><small>{Math.round(item.mastery_percentage)}%</small></div>) : <div className="empty-note">Submit a challenge to build topic mastery.</div>}</div><div className="panel performance-panel"><div className="panel-heading compact"><div><h2>Recent performance</h2><p>Your last five submissions</p></div></div>{progress.history.length ? progress.history.slice(0, 5).map((item) => <div className="performance-row" key={item.id}><span>{item.title}</span><div className="performance-track"><span style={{ width: `${item.score}%` }} /></div><b>{item.score}%</b></div>) : <div className="empty-note">Submit a challenge to see your performance summary.</div>}</div></div></section>;
}

function StatSimple({ icon, label, value, tone }: { icon: React.ReactNode; label: string; value: string; tone: string }) {
  return <div className="panel stat-card simple-stat"><div className={`stat-icon ${tone}`}>{icon}</div><span className="stat-label">{label}</span><strong>{value}</strong></div>;
}

function HistoryPage({ history, onPractice, onOpen }: { history: HistoryItem[]; onPractice: () => void; onOpen: (item: HistoryItem) => void }) {
  return <section className="content-column"><PageHeading eyebrow="YOUR JOURNEY" title="Recent submissions" sub="Review the five most recent submissions saved to your account." />{history.length === 0 ? <div className="panel history-empty"><div className="empty-icon"><Clock3 size={20} /></div><h2>Nothing here just yet</h2><p>Your submitted challenges will show up here.</p><button className="button button-primary" onClick={onPractice}>Find a challenge <ArrowRight size={15} /></button></div> : <div className="panel history-table-wrap"><div className="history-table-head"><span>CHALLENGE</span><span>LANGUAGE</span><span>SUBMITTED</span><span>VERDICT</span><span>TESTS</span></div>{history.map((item) => <button className="history-row history-row-button" key={item.id} onClick={() => onOpen(item)}><div><b>{item.title}</b><DifficultyBadge difficulty={item.difficulty} /></div><span className="table-language"><span className="language-icon small">{iconForLanguage(item.language)}</span>{item.language}</span><span>{new Date(item.completedAt).toLocaleDateString()}</span><strong className={`score-pill ${item.verdict !== "passed" ? "failed" : ""}`}>{item.verdict === "passed" ? "Passed" : "Failed"}</strong><span>{item.passedTests}/{item.totalTests}</span></button>)}</div>}</section>;
}

function AchievementsPage({ unlocked }: { unlocked: Set<string> }) {
  return <section className="content-column"><PageHeading eyebrow="MILESTONES" title="Achievements" sub="Every badge is earned by showing up and sharpening your skills." /><div className="achievement-summary"><div className="achievement-summary-icon"><Trophy size={18} /></div><div><b>{unlocked.size} of {achievements.length} unlocked</b><span>Keep practicing to collect them all.</span></div><div className="achievement-summary-track"><span style={{ width: `${(unlocked.size / achievements.length) * 100}%` }} /></div></div><div className="achievement-grid">{achievements.map((item) => { const earned = unlocked.has(item.id); return <div className={`panel achievement-card ${earned ? "earned" : "locked"}`} key={item.id}><div className="achievement-emblem">{earned ? item.icon : <LockKeyhole size={18} />}</div><span className={`achievement-state ${earned ? "earned" : ""}`}>{earned ? "UNLOCKED" : "LOCKED"}</span><h3>{item.title}</h3><p>{item.description}</p>{!earned && <span className="achievement-progress"><LockKeyhole size={12} /> Keep practicing</span>}</div>; })}</div></section>;
}

export default App;
