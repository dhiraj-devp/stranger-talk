<?php

namespace App\Support;

class ConversationPrompts
{
    public static function starters(): array
    {
        return [
            'First conversation' => [
                'What did you do earlier today?',
                'What is one thing you are looking forward to this week?',
                'How do you usually spend a free evening?',
                'What is a small habit you enjoy?',
                'Are you someone who talks a lot, or do you like a quieter conversation?',
            ],
            'Funny' => [
                'What is a harmless opinion you will defend anyway?',
                'Which everyday chore would you happily never do again?',
                'What is the most useless talent you have?',
                'If your week had a title, what would it be?',
                'What snack do you take more seriously than you should?',
            ],
            'Music' => [
                'What song have you played more than once this week?',
                'Do you listen to music while travelling, or do you prefer quiet?',
                'Which concert or live show would you still like to attend?',
                'Is there a film song you know even when you do not know the film?',
                'What kind of music fits a late-night drive?',
            ],
            'Movies' => [
                'Which film could you watch again without checking the time?',
                'Do you prefer a story that ends neatly, or one that leaves a question?',
                'Which actor or director do you follow?',
                'What is a film people love that you have not seen yet?',
                'Is there a scene you still quote with friends?',
            ],
            'Travel' => [
                'Which place in India would you like to visit next?',
                'Do you prefer a city trip or somewhere quieter?',
                'What is a train, bus, or road journey you remember?',
                'Hill station, coast, or a city you already know well?',
                'What do you always carry when you travel?',
            ],
            'Food' => [
                'What is a meal you could eat every week?',
                'Sweet, spicy, or something in between?',
                'Is there a street food you will cross the road for?',
                'Do you cook, or do you know exactly where to order from?',
                'What is a festival dish you wait for?',
            ],
            'Hobbies' => [
                'What do you do when you have an hour with no plan?',
                'Are you following a sport this season?',
                'What hobby did you start and then abandon?',
                'Do you read, play games, or watch something to unwind?',
                'Is there a skill you would like to be casually good at?',
            ],
            'General' => [
                'What is a view you changed your mind about?',
                'Morning person, or does the day start later for you?',
                'What is something ordinary that you enjoy more than most people?',
                'Which subject in school turned out to be useful later?',
                'What is a kind thing a stranger once did for you?',
            ],
            'Hindi' => [
                'Aaj ka din kaisa raha? (How has your day been?)',
                'Aap gana sunte waqt kaun si bhasha pasand karte hain? (Which language do you like for songs?)',
                'India mein aap agli chhutti kahan bitana chahenge? (Where in India would you spend your next day off?)',
                'Aapko kaun sa khana ghar jaisa lagta hai? (Which food feels like home?)',
                'Shaam ko aap aksar kya karte hain? (What do you usually do in the evening?)',
            ],
        ];
    }

    public static function questions(): array
    {
        return [
            'Curiosity' => [
                'What is something new you learned recently that surprised you?',
                'Which skill looks easy from the outside but takes real patience?',
                'If you had one extra hour every evening, how would you use it?',
                'What topic could you talk about for ten minutes with no preparation?',
                'What question do you wish people asked you more often?',
            ],
            'Interesting' => [
                'What is a place in your city that visitors usually miss?',
                'Which language do you wish you could speak a little better?',
                'What is a tradition from your region that you still like?',
                'If you could learn one practical skill this year, what would it be?',
                'What is a story your family tells too often?',
            ],
            'Memories' => [
                'What was your favourite game to play outside as a kid?',
                'Which school or college trip do you still laugh about?',
                'What smell instantly brings back an old memory?',
                'What was the first thing you bought with your own money?',
                'Which festival memory stands out the most to you?',
            ],
            'Pop culture' => [
                'Which web series did you finish faster than expected?',
                'What book or video changed how you think about something?',
                'Is there a celebrity interview or podcast you recommend?',
                'Which song from ten years ago still hits every time?',
                'What fictional world would you spend a weekend visiting?',
            ],
            'Travel & places' => [
                'What is the best sunrise or sunset spot you have seen in person?',
                'If you could swap weather with another city for a week, which one?',
                'What is one thing every traveller should try in your state?',
                'Do you prefer famous landmarks or quiet backstreets?',
                'Which food city in India is still on your wish list?',
            ],
            'Light debate' => [
                'Chai or filter coffee — and how strongly do you feel about it?',
                'Is it better to arrive ten minutes early or right on time?',
                'Are spoilers ever okay after a movie has been out for a month?',
                'Phone call or voice note — which one is less annoying?',
                'Is winter better than monsoon where you live?',
            ],
            'Future & goals' => [
                'What is one small goal you actually want to finish this month?',
                'Where do you picture living if work or college location did not matter?',
                'What habit would make your mornings ten times calmer?',
                'If you started a tiny weekend project tomorrow, what would it be?',
                'What is one place you want to see before turning thirty?',
            ],
            'Hindi' => [
                'Aapne haal hi mein kaun si achhi movie ya series dekhi? (What good movie or series did you watch recently?)',
                'Aapke shehar ki sabse khaas cheez kya hai? (What is the most special thing about your city?)',
                'Subah uthne ke baad aap sabse pehle kya karte hain? (What is the first thing you do after waking up?)',
                'Aapko kaun sa mausam sabse zyada pasand hai? (Which season do you like the most?)',
                'Bachpan ka koi mazedaar kissa yaad hai? (Do you remember a funny childhood story?)',
            ],
        ];
    }

    public static function rather(): array
    {
        return [
            'Everyday' => [
                'Would you rather have a quiet morning or a long evening with friends?',
                'Would you rather cook a simple meal or spend that time on a walk?',
                'Would you rather plan a day or decide as you go?',
                'Would you rather live near a railway station or near a park?',
                'Would you rather wake up naturally at six or stay up comfortably past midnight?',
                'Would you rather work from a quiet desk at home or a busy café?',
            ],
            'Travel' => [
                'Would you rather take a night train or an early flight?',
                'Would you rather revisit a city you know or go somewhere new in India?',
                'Would you rather spend a day at the coast or in the hills?',
                'Would you rather travel with a list or with no fixed plan?',
                'Would you rather pack only a backpack for a week or bring everything in a big suitcase?',
                'Would you rather drive through monsoon roads or crisp winter highways?',
            ],
            'Food and culture' => [
                'Would you rather eat something familiar or try a dish from another state?',
                'Would you rather watch a new film or a match you care about?',
                'Would you rather listen to an old song or something released this month?',
                'Would you rather celebrate a festival at home or in a crowded street?',
                'Would you rather give up street food for a year or desserts for a year?',
                'Would you rather have masala chai every morning or filter coffee every afternoon?',
            ],
            'Entertainment' => [
                'Would you rather binge an entire series in one weekend or watch one episode a week?',
                'Would you rather watch a film in a packed theatre or alone with headphones?',
                'Would you rather read the book first or enjoy the adaptation first?',
                'Would you rather listen to comedy podcasts or true-story documentaries?',
                'Would you rather replay your favourite classic movie or try a random thriller?',
                'Would you rather attend a live concert or a stand-up comedy show?',
            ],
            'Fun & hypothetical' => [
                'Would you rather speak every language fluently or play every instrument well?',
                'Would you rather know how to fix any gadget or cook any cuisine?',
                'Would you rather teleport to any city for dinner or pause time for two extra hours of sleep?',
                'Would you rather always find the best seat or never hit a red traffic light?',
                'Would you rather have a photographic memory for faces or for directions?',
                'Would you rather spend a month with no social media or a month with no streaming apps?',
            ],
            'Work & study' => [
                'Would you rather have a four-day work week or shorter six-hour days?',
                'Would you rather solve one tough problem alone or brainstorm with three teammates?',
                'Would you rather take notes on paper or keep everything on your phone?',
                'Would you rather present live on camera or write a detailed summary?',
                'Would you rather start a new project from scratch or polish an existing one?',
                'Would you rather learn a practical skill from a mentor or figure it out by building?',
            ],
        ];
    }

    public static function topics(): array
    {
        return [
            'Travel' => [
                'A journey in India that took longer than planned',
                'A city that feels completely different at night',
                'The best window seat view you have ever had',
                'An underrated town worth a weekend trip',
                'Train food versus highway dhaba stops',
                'One place you would recommend to a first-time visitor',
            ],
            'Music' => [
                'A song that reminds you of college or school',
                'Live concerts versus a great pair of earphones',
                'A playlist built for a rainy evening',
                'Regional music that more people should hear',
                'The last song that got stuck in your head',
                'Background music while working versus silence',
            ],
            'Food' => [
                'A breakfast you miss whenever you travel',
                'Street food stalls you actually trust',
                'A recipe nobody in your family agrees on',
                'The best late-night snack after studying or working',
                'A dish from another state that surprised you',
                'Home-cooked comfort food on a tired Sunday',
            ],
            'Films' => [
                'A film that got better the second time you watched it',
                'Classic theatre interval snacks',
                'A character you understood only years later',
                'A movie ending that sparked a debate with friends',
                'Short web series versus full-length cinema',
                'A director or actor whose work you never skip',
            ],
            'Sport' => [
                'A cricket match finish you still remember clearly',
                'Playing a sport versus watching it live',
                'A neighbourhood game from childhood',
                'Morning walks, gym sessions, or outdoor sports',
                'An underdog win that nobody expected',
                'Staying up late for big tournaments',
            ],
            'Technology' => [
                'A phone habit you would genuinely like to drop',
                'The last genuinely useful thing you learned online',
                'Navigating cities before and after map apps',
                'One simple app that saves you time every day',
                'Laptop setup upgrades that actually mattered',
                'Digital clutter versus staying minimal',
            ],
            'Culture' => [
                'A festival custom you explain to friends from other states',
                'A regional word that does not translate neatly into English',
                'Traditional outfits you wear only once or twice a year',
                'How weddings differ across regions',
                'Books or folklore stories you grew up hearing',
                'Tea stalls as everyday meeting spots',
            ],
            'Everyday' => [
                'A daily commute route you know by heart',
                'The ideal Sunday with zero obligations',
                'A local shopkeeper who already knows your order',
                'Small habits that make busy weekdays calmer',
                'First apartment or hostel memories',
                'Balancing online time with real-world hobbies',
            ],
        ];
    }

    public static function payload(array $groups, bool $topics = false): array
    {
        $flat = [];
        foreach ($groups as $items) {
            foreach ($items as $item) {
                $flat[] = $item;
            }
        }

        return [
            'groups' => $groups,
            'flat' => $flat,
            'topics' => $topics,
        ];
    }
}
