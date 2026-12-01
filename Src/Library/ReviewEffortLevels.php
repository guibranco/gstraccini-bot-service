<?php

namespace GuiBranco\GStracciniBot\Library;

/**
 * The levels of review effort: the minimum score of each, its display name
 * and its pull request label (review-effort/trivial to review-effort/very-heavy,
 * or "⚡ review-effort/trivial" and so on in repositories using label icons).
 *
 * The labels are a family of their own, apart from the "effort" labels of
 * config/labels.json, which tell how long a task takes to do, not to review.
 */
class ReviewEffortLevels
{
    /** The prefix of every review effort label. */
    public const LABEL_PREFIX = "review-effort/";

    public const TRIVIAL    = "trivial";
    public const LIGHT      = "light";
    public const MODERATE   = "moderate";
    public const HEAVY      = "heavy";
    public const VERY_HEAVY = "very-heavy";


    /**
     * The level of a score: the heaviest whose minimum the score reaches.
     *
     * @param float $score The effort score.
     *
     * @return string One of the level constants.
     */
    public function levelFor(float $score): string
    {
        $level = self::TRIVIAL;
        foreach ($this->minimums() as $name => $minimum) {
            if ($score >= $minimum) {
                $level = $name;
            }
        }

        return $level;

    }//end levelFor()


    /**
     * The display name of a level, shown in the check run and the comment.
     *
     * @param string $level One of the level constants.
     *
     * @return string
     */
    public function nameOf(string $level): string
    {
        $names = $this->names();
        if (array_key_exists($level, $names) === false) {
            return $level;
        }

        return $names[$level];

    }//end nameOf()


    /**
     * The pull request label of a level.
     *
     * @param string $level One of the level constants.
     *
     * @return string
     */
    public function labelFor(string $level): string
    {
        return sprintf("%s%s", self::LABEL_PREFIX, $level);

    }//end labelFor()


    /**
     * The pull request label of a level, with its icon, as repositories using
     * the "icons" label style have it (config/labels.json, textWithIcon).
     *
     * @param string $level One of the level constants.
     *
     * @return string
     */
    public function labelWithIconFor(string $level): string
    {
        $icons = $this->icons();
        if (array_key_exists($level, $icons) === false) {
            return $this->labelFor($level);
        }

        return sprintf("%s %s", $icons[$level], $this->labelFor($level));

    }//end labelWithIconFor()


    /**
     * Whether a label is a review effort label, with or without its icon.
     *
     * @param string $label The label name.
     *
     * @return boolean
     */
    public function isEffortLabel(string $label): bool
    {
        return preg_match('/^(\S+\s+)?review-effort\//iu', $label) === 1;

    }//end isEffortLabel()


    /**
     * The review effort labels of a pull request other than the target one.
     *
     * @param string[] $currentLabels The names of the labels the pull request has.
     * @param string   $target        The review effort label the pull request should have.
     *
     * @return string[] The stale labels, with the names as they are on the pull request.
     */
    public function staleLabels(array $currentLabels, string $target): array
    {
        $stale = [];
        foreach ($currentLabels as $label) {
            if ($this->isEffortLabel($label) === true && strcasecmp($label, $target) !== 0) {
                $stale[] = $label;
            }
        }

        return $stale;

    }//end staleLabels()


    /**
     * Whether the pull request already has the target label.
     *
     * @param string[] $currentLabels The names of the labels the pull request has.
     * @param string   $target        The label the pull request should have.
     *
     * @return boolean
     */
    public function hasLabel(array $currentLabels, string $target): bool
    {
        foreach ($currentLabels as $label) {
            if (strcasecmp($label, $target) === 0) {
                return true;
            }
        }

        return false;

    }//end hasLabel()


    /**
     * The levels, from the lightest, with the minimum score of each.
     *
     * @return array<string, float>
     */
    private function minimums(): array
    {
        $minimums = [];
        $minimums[self::TRIVIAL]    = 0.0;
        $minimums[self::LIGHT]      = 5.0;
        $minimums[self::MODERATE]   = 15.0;
        $minimums[self::HEAVY]      = 35.0;
        $minimums[self::VERY_HEAVY] = 70.0;

        return $minimums;

    }//end minimums()


    /**
     * The icon of each level, as in its display name.
     *
     * @return array<string, string>
     */
    private function icons(): array
    {
        $icons = [];
        $icons[self::TRIVIAL]    = "⚡";
        $icons[self::LIGHT]      = "☕";
        $icons[self::MODERATE]   = "🧠";
        $icons[self::HEAVY]      = "🔍";
        $icons[self::VERY_HEAVY] = "🪓";

        return $icons;

    }//end icons()


    /**
     * The display name of each level.
     *
     * @return array<string, string>
     */
    private function names(): array
    {
        $names = [];
        $names[self::TRIVIAL]    = "⚡ Trivial (~5 min)";
        $names[self::LIGHT]      = "☕ Light (~15 min)";
        $names[self::MODERATE]   = "🧠 Moderate (~30 min)";
        $names[self::HEAVY]      = "🔍 Heavy (~1 h)";
        $names[self::VERY_HEAVY] = "🪓 Very heavy (consider splitting)";

        return $names;

    }//end names()


}//end class
